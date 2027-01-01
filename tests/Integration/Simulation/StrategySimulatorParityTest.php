<?php

declare(strict_types=1);

namespace App\Tests\Integration\Simulation;

use App\Broker\BrokerageFeeCalculator;
use App\Engine\CycleOpener;
use App\Engine\DailyStrategyEngine;
use App\Entity\Execution;
use App\Entity\LogEntry;
use App\Entity\PortfolioSnapshot;
use App\Enum\ExecutionSide;
use App\Enum\LogAction;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Simulation\SimulationParameters;
use App\Simulation\SimulationResult;
use App\Simulation\StrategySimulator;
use App\Strategy\GridCalculator;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;
use App\Strategy\QuantityCalculator;
use App\Strategy\Sale\SalesStrategySelector;
use App\Strategy\SellTargetCalculator;
use App\Strategy\VehicleLimitCalculator;
use App\Tests\Integration\Engine\EngineTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Le simulateur doit donner les mêmes achats, les mêmes ventes et la même valeur du portefeuille que le moteur.
 *
 * Le scénario principal, généré mais toujours identique, enchaîne hausse, krach avec un gap à l'ouverture, rebond,
 * nouveaux plus hauts, nouvelle baisse et reprise : ses tests vérifient d'abord que le moteur y rencontre les cas
 * délicats (refus faute de trésorerie, ventes en phases 2 et 4, ventes de parts CORE). Un scénario court, écrit à la
 * main, couvre la dérive des limites, trop rare dans le premier pour changer un achat.
 *
 * Toutes les séances partent d'un CAC à 6 000 et d'un LVC à 20 €. Le LVC suit deux fois la variation quotidienne du CAC.
 *
 * Environ une minute : à écarter pendant le développement avec `vendor/bin/phpunit --exclude-group lent`.
 */
#[Group('lent')]
final class StrategySimulatorParityTest extends EngineTestCase
{
    /**
     * Segments du scénario principal : nombre de séances et variation totale du CAC (%).
     */
    private const SEGMENTS = [
        [30, 6],
        [25, -30],
        [15, 12],
        [20, -15],
        [40, 35],
        [30, 0],
        [30, -20],
        [40, 25],
    ];

    /** Séance du krach où le CAC ouvre en baisse de 5 % */
    private const GAP_DAY = 45;

    private const SETUP_DATE = '2021-01-04';

    public function testPariteEnPourcentageDuPortefeuille(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT)->setPositionSizePercent('10.00');
        $this->plan->getPortfolio()?->setInitialCapital('10000.00');

        $this->assertParity($this->scenario());
        $this->assertScenarioCoversDifficultCases();
    }

    public function testPariteEnMontantFixe(): void
    {
        // Lignes de 750 € sur 7 500 €, comme les autres tests du moteur
        $this->assertParity($this->scenario());
        $this->assertScenarioCoversDifficultCases();
    }

    public function testPariteQuandUneLimiteDerive(): void
    {
        // Premier seuil à 5 640 (-6 %), limite à 17,60 €. Deux allers-retours de -5 % et +5,26 % sous le plus haut : le
        // levier quotidien fait perdre au LVC plus de 1 %, la limite est recalculée à 17,42 €
        $roundTrip = [[0, 0, -0.05, -0.05], [0, 0.0526, 0, 0.0526]];
        $marketDays = $this->days([...$roundTrip, ...$roundTrip, [0, 0, -0.058, -0.04]]);

        $this->assertParity($marketDays);

        // Le LVC est descendu à 17,49 €, sous l'ancienne limite mais pas sous la nouvelle : le moteur n'a rien acheté
        $messages = array_map(static fn (LogEntry $entry): string => (string) $entry->getMessage(), $this->logEntries());
        self::assertNotEmpty(array_filter($messages, static fn (string $message): bool => str_starts_with($message, "Ordre d'achat recalculé")));
        self::assertSame(0, $this->entityManager->getRepository(Execution::class)->count([]));
        $lastDay = end($marketDays);
        self::assertNotFalse($lastDay);
        self::assertEqualsWithDelta(17.49, (float) $lastDay->vehicle->low, 0.005);
    }

    public function testPariteQuandUnVieilOrdreDevientTropLointain(): void
    {
        $marketDays = $this->days([
            // R1 achetée à 17,60 €, pour le CORE : R2 (5 520) et R3 (5 400) restent en attente
            [0, 0, -0.065, -0.05],
            // Le CAC passe de 5 700 à 11 470, plus du double de leurs seuils
            ...array_fill(0, 12, [0, 0.06, 0, 0.06]),
            // À 11 014 puis 10 904, la limite de R2 est de nouveau calculable, pas celle de R3
            [0, 0, -0.03, -0.03],
            [0, 0, -0.01, -0.01],
            [0, 0, -0.01, -0.01],
        ]);

        $this->assertParity($marketDays);

        $lastDay = end($marketDays);
        self::assertNotFalse($lastDay);
        $recalculated = array_filter($this->logEntries(), static fn (LogEntry $entry): bool => $entry->getMarketDate() == $lastDay->date && LogAction::TRAILING_ADJUSTMENT === $entry->getAction());
        $thresholds = array_map(static fn (LogEntry $entry): mixed => $entry->getPayload()['underlyingBuyLimit'] ?? null, $recalculated);
        self::assertContains('5520.0000', $thresholds);
        self::assertNotContains('5400.0000', $thresholds);
    }

    /**
     * @param list<MarketDay> $marketDays Séance de configuration, puis séances à traiter
     */
    private function assertParity(array $marketDays): void
    {
        $setupDay = array_shift($marketDays) ?? self::fail('Il faut au moins la séance de configuration.');

        $result = $this->simulator()->simulate($this->parameters(), $setupDay, $marketDays);
        $this->runEngine($setupDay, $marketDays);

        self::assertSame($this->engineTrades(), $this->simulatedTrades($result));

        $snapshots = $this->entityManager->getRepository(PortfolioSnapshot::class)->findBy(['portfolio' => $this->plan->getPortfolio()], ['snapshotDate' => 'ASC']);
        self::assertCount(\count($result->points), $snapshots);
        foreach ($snapshots as $index => $snapshot) {
            $point = $result->points[$index];
            $date = $point->date->format('d/m/Y');
            self::assertEquals($snapshot->getSnapshotDate(), $point->date);
            self::assertEqualsWithDelta((float) $snapshot->getTotalEquity(), $point->equity, 0.01, "Valeur du portefeuille au $date");
            self::assertEqualsWithDelta((float) $snapshot->getCashAmount(), $point->cash, 0.01, "Trésorerie au $date");
        }
    }

    /**
     * Construit avec les services du moteur : tant que rien ne l'utilise, le conteneur retire le simulateur.
     */
    private function simulator(): StrategySimulator
    {
        $container = self::getContainer();

        return new StrategySimulator(
            $container->get(GridCalculator::class),
            $container->get(VehicleLimitCalculator::class),
            $container->get(QuantityCalculator::class),
            $container->get(SellTargetCalculator::class),
            $container->get(SalesStrategySelector::class),
            $container->get(BrokerageFeeCalculator::class),
            $container->get(HoldingCalculator::class),
            $container->get(PhaseResolver::class),
            (float) $container->getParameter('app.order_tolerance_percent'),
        );
    }

    /**
     * @param list<MarketDay> $marketDays
     */
    private function runEngine(MarketDay $setupDay, array $marketDays): void
    {
        $vehicle = $this->plan->getVehicle() ?? self::fail();
        $underlying = $vehicle->getUnderlying() ?? self::fail();
        $allDays = [$setupDay, ...$marketDays];
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($underlying, array_map(static fn (MarketDay $day): QuoteData => $day->underlying, $allDays));
        $quoteRepository->upsert($vehicle, array_map(static fn (MarketDay $day): QuoteData => $day->vehicle, $allDays));

        // Comme PortfolioSetup : premier cycle ouvert sur le plus haut de la séance de configuration
        $this->entityManager->flush();
        self::getContainer()->get(CycleOpener::class)->open($this->plan, (float) $setupDay->underlying->high, $setupDay);
        $this->plan->setLastProcessedDate($setupDay->date);
        $this->entityManager->flush();

        self::assertSame(\count($marketDays), self::getContainer()->get(DailyStrategyEngine::class)->run($this->plan));
    }

    private function assertScenarioCoversDifficultCases(): void
    {
        $messages = array_map(static fn (LogEntry $entry): string => (string) $entry->getMessage(), $this->logEntries());
        $count = static fn (string $needle): int => \count(array_filter($messages, static fn (string $message): bool => str_contains($message, $needle)));

        self::assertGreaterThan(0, $count('Achat impossible'), 'Le scénario doit comporter un refus faute de trésorerie.');
        self::assertGreaterThan(0, $count('(phase 4)'), 'Le scénario doit comporter une vente en phase 4.');
        self::assertGreaterThan(0, $count('du CORE'), 'Le scénario doit comporter une vente de parts CORE.');
        self::assertGreaterThan(0, $count('(phase 2)'), 'Le scénario doit comporter une vente en phase 2.');
    }

    private function parameters(): SimulationParameters
    {
        $plan = $this->plan;
        $sizing = $plan->getPositionSizing();

        return new SimulationParameters(
            initialCapital: (float) $plan->getPortfolio()?->getInitialCapital(),
            leverage: (float) $plan->getVehicle()?->getLeverage(),
            spread: $plan->getSpread(),
            linesPerCycle: $plan->getLinesPerCycle(),
            sellTargetPercent: (float) $plan->getSellTargetPercent(),
            coreTargetPercent: (float) $plan->getCoreTargetPercent(),
            phaseThresholds: $plan->getPhaseThresholds(),
            positionSizing: $sizing,
            positionSize: (float) (PositionSizing::PERCENT === $sizing ? $plan->getPositionSizePercent() : $plan->getPositionSize()),
            allocationPercent: (float) $plan->getAllocationPercent(),
        );
    }

    /**
     * Ordres du moteur, regroupés par séance, sens et prix : le moteur enregistre une vente de CORE ligne par ligne, avec
     * des frais répartis, quand le simulateur l'enregistre en une fois.
     *
     * @return array<string, array{int, float}> Quantité et frais, par « date sens prix »
     */
    private function engineTrades(): array
    {
        $executions = $this->entityManager->getRepository(Execution::class)->findBy([], ['tradeDate' => 'ASC', 'id' => 'ASC']);

        return $this->group(array_map(static fn (Execution $execution): array => [
            'date' => $execution->getTradeDate() ?? self::fail(),
            'side' => $execution->getSide() ?? self::fail(),
            'quantity' => (int) $execution->getQuantity(),
            'price' => (float) $execution->getPrice(),
            'fees' => (float) $execution->getFees(),
        ], $executions));
    }

    /**
     * @return array<string, array{int, float}>
     */
    private function simulatedTrades(SimulationResult $result): array
    {
        return $this->group($result->trades);
    }

    /**
     * @param list<array{date: \DateTimeImmutable, side: ExecutionSide, quantity: int, price: float, fees: float}> $trades
     *
     * @return array<string, array{int, float}>
     */
    private function group(array $trades): array
    {
        $grouped = [];
        foreach ($trades as $trade) {
            $key = sprintf('%s %s %.4f', $trade['date']->format('Y-m-d'), $trade['side']->value, $trade['price']);
            [$quantity, $fees] = $grouped[$key] ?? [0, 0.0];
            $grouped[$key] = [$quantity + $trade['quantity'], round($fees + $trade['fees'], 2)];
        }

        return $grouped;
    }

    /**
     * Séances du scénario principal. Le hasard est initialisé : le scénario est toujours le même.
     *
     * @return list<MarketDay>
     */
    private function scenario(): array
    {
        mt_srand(20_210_104);
        $noise = static fn (float $amplitude): float => (mt_rand(-1000, 1000) / 1000) * $amplitude;

        $changes = [];
        foreach (self::SEGMENTS as [$length, $totalPercent]) {
            $drift = (1 + $totalPercent / 100) ** (1 / $length) - 1;
            for ($i = 0; $i < $length; ++$i) {
                $open = self::GAP_DAY === \count($changes) + 1 ? -0.05 : $noise(0.003);
                $close = (1 + $drift) * (1 + $noise(0.008)) - 1;
                $changes[] = [$open, max($open, $close) + abs($noise(0.006)), min($open, $close) - abs($noise(0.006)), $close];
            }
        }

        return $this->days($changes);
    }

    /**
     * Séance de configuration, puis une séance par jour ouvré pour chaque variation du CAC.
     *
     * Les variations sont l'ouverture, le plus haut, le plus bas et la clôture, relatifs à la clôture précédente.
     *
     * @param list<array{float|int, float|int, float|int, float|int}> $changes
     *
     * @return list<MarketDay>
     */
    private function days(array $changes): array
    {
        $date = new \DateTimeImmutable(self::SETUP_DATE);
        $cacClose = 6000.0;
        $lvcClose = 20.0;
        $days = [new MarketDay($date, new QuoteData($date, $cacClose, $cacClose, $cacClose, $cacClose), new QuoteData($date, $lvcClose, $lvcClose, $lvcClose, $lvcClose))];

        foreach ($changes as $change) {
            $date = $date->modify('+1 weekday');
            $cac = array_map(static fn (float|int $variation): float => $cacClose * (1 + $variation), $change);
            $lvc = array_map(static fn (float|int $variation): float => $lvcClose * (1 + 2 * $variation), $change);
            $days[] = new MarketDay($date, new QuoteData($date, ...$cac), new QuoteData($date, ...$lvc));
            $cacClose = $cac[3];
            $lvcClose = $lvc[3];
        }

        return $days;
    }
}
