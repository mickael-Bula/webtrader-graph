<?php

declare(strict_types=1);

namespace App\Tests\Integration\Simulation;

use App\Broker\BrokerageFeeCalculator;
use App\Entity\Instrument;
use App\Entity\TradingPlan;
use App\Enum\InstrumentType;
use App\Enum\PositionSizing;
use App\MarketData\QuoteData;
use App\Repository\InstrumentRepository;
use App\Repository\QuoteRepository;
use App\Simulation\SimulationParameters;
use App\Simulation\SimulationRunner;
use App\Simulation\StrategySimulator;
use App\Simulation\YearSimulation;
use App\Strategy\GridCalculator;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;
use App\Strategy\QuantityCalculator;
use App\Strategy\Sale\SalesStrategySelector;
use App\Strategy\SellTargetCalculator;
use App\Strategy\VehicleLimitCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Quelques séances de fin 2024 à début 2026, sans achat : le CAC ne descend pas jusqu'au premier seuil.
 */
final class SimulationRunnerTest extends KernelTestCase
{
    /**
     * Clôtures du CAC et du LVC ; chaque séance ouvre, monte et descend à sa clôture.
     */
    private const CLOSES = [
        '2024-12-30' => [8000, 20.0],
        '2025-01-02' => [8100, 20.5],
        '2025-06-02' => [7600, 18.9],
        '2025-12-31' => [8200, 21.0],
        '2026-01-02' => [8300, 21.5],
        '2026-01-05' => [8000, 20.0],
    ];

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testSimuleDepuisChaqueAnneeQuiAUneSeanceDeConfiguration(): void
    {
        $this->importQuotes();

        // 2024 n'a aucune séance avant son 1er janvier
        $simulations = $this->runner()->run($this->parameters(), 2024);

        self::assertSame([2025, 2026], array_map(static fn (YearSimulation $simulation): int => $simulation->year, $simulations));

        [$from2025, $from2026] = $simulations;
        self::assertEquals(new \DateTimeImmutable('2024-12-30'), $from2025->setupDate);
        self::assertSame([
            '2024-12-30' => 10_000.0,
            '2025-01-02' => 10_125.0,
            '2025-06-02' => 9500.0,
            '2025-12-31' => 10_250.0,
            '2026-01-02' => 10_375.0,
            '2026-01-05' => 10_000.0,
        ], $from2025->cac);
        self::assertSame([10_000.0, 10_250.0, 9450.0, 10_500.0, 10_750.0, 10_000.0], array_values($from2025->lvc));
        self::assertNull($from2025->error);
        self::assertSame(array_keys($from2025->cac), array_keys($from2025->strategy));
        // Aucun achat : le portefeuille reste en espèces
        self::assertSame([10_000.0], array_unique(array_values($from2025->strategy)));
        self::assertSame(0, $from2025->buyCount);

        self::assertEquals(new \DateTimeImmutable('2025-12-31'), $from2026->setupDate);
        self::assertSame(['2025-12-31' => 10_000.0, '2026-01-02' => 10_121.95, '2026-01-05' => 9756.1], $from2026->cac);
        self::assertEqualsWithDelta(-2.439, $from2026->cacSummary()->totalReturnPercent, 0.001);
    }

    public function testUneErreurDuMoteurNEmpechePasLaComparaison(): void
    {
        $this->importQuotes();

        // Avec un levier de 30, la limite du premier seuil (-6 %) est négative
        $simulations = $this->runner()->run($this->parameters(leverage: 30), 2026);

        self::assertCount(1, $simulations);
        self::assertNotNull($simulations[0]->error);
        self::assertSame([], $simulations[0]->strategy);
        self::assertNull($simulations[0]->strategySummary());
        self::assertCount(3, $simulations[0]->cac);
    }

    public function testReprendLesReglagesDuPlanSaufLeCapitalEtLaTailleDesLignes(): void
    {
        $this->importQuotes();
        $plan = (new TradingPlan())
            ->setSpread(3)
            ->setLinesPerCycle(4)
            ->setSellTargetPercent('8.00')
            ->setCoreTargetPercent('30.00')
            ->setPhaseThresholds([20, 40, 70])
            ->setPositionSize('750.00');

        $parameters = $this->runner()->parameters($plan);

        self::assertEquals(new SimulationParameters(
            initialCapital: 10_000,
            leverage: 2,
            spread: 3,
            linesPerCycle: 4,
            sellTargetPercent: 8,
            coreTargetPercent: 30,
            phaseThresholds: [20, 40, 70],
            positionSizing: PositionSizing::PERCENT,
            positionSize: 5,
        ), $parameters);
    }

    public function testSansLvcLaSimulationEstImpossible(): void
    {
        $this->expectException(\DomainException::class);

        $this->runner()->parameters(new TradingPlan());
    }

    public function testSansCotationIlNYARienASimuler(): void
    {
        $this->instruments();

        self::assertSame([], $this->runner()->run($this->parameters()));
    }

    /**
     * Construit avec les services du moteur : tant que rien ne l'utilise, le conteneur retire le simulateur.
     */
    private function runner(): SimulationRunner
    {
        $container = self::getContainer();
        $simulator = new StrategySimulator(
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

        return new SimulationRunner($container->get(InstrumentRepository::class), $container->get(QuoteRepository::class), $simulator);
    }

    private function parameters(float $leverage = 2): SimulationParameters
    {
        return new SimulationParameters(10_000, $leverage, 2, 3, 10, 25, [25, 50, 75], PositionSizing::PERCENT, 5);
    }

    /**
     * @return array{Instrument, Instrument} CAC et LVC
     */
    private function instruments(): array
    {
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $this->entityManager->persist($cac);
        $this->entityManager->persist($lvc);
        $this->entityManager->flush();

        return [$cac, $lvc];
    }

    private function importQuotes(): void
    {
        [$cac, $lvc] = $this->instruments();
        $cacQuotes = [];
        $lvcQuotes = [];
        foreach (self::CLOSES as $date => [$cacClose, $lvcClose]) {
            $tradingDate = new \DateTimeImmutable($date);
            $cacQuotes[] = new QuoteData($tradingDate, $cacClose, $cacClose, $cacClose, $cacClose);
            $lvcQuotes[] = new QuoteData($tradingDate, $lvcClose, $lvcClose, $lvcClose, $lvcClose);
        }

        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, $cacQuotes);
        $quoteRepository->upsert($lvc, $lvcQuotes);
    }
}
