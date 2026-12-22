<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Entity\Instrument;
use App\Entity\TradingPlan;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\Repository\InstrumentRepository;
use App\Repository\QuoteRepository;

/**
 * Simule la stratégie depuis le 1er janvier de chaque année, sur le LVC, avec un portefeuille de 10 000 € et des lignes de
 * 5 % du portefeuille. Les autres réglages sont ceux du plan.
 */
final readonly class SimulationRunner
{
    public const FIRST_YEAR = 2018;
    public const INITIAL_CAPITAL = 10_000.0;
    public const POSITION_SIZE_PERCENT = 5.0;
    public const VEHICLE_SYMBOL = 'LVC.PA';

    public function __construct(
        private InstrumentRepository $instrumentRepository,
        private QuoteRepository $quoteRepository,
        private StrategySimulator $simulator,
    ) {
    }

    /**
     * Réglages de la simulation : ceux du plan, sauf le capital, la taille des lignes, le véhicule et la part allouée.
     *
     * @throws \DomainException si le LVC n'existe pas
     */
    public function parameters(TradingPlan $plan): SimulationParameters
    {
        return new SimulationParameters(
            initialCapital: self::INITIAL_CAPITAL,
            leverage: (float) $this->vehicle()->getLeverage(),
            spread: $plan->getSpread(),
            linesPerCycle: $plan->getLinesPerCycle(),
            sellTargetPercent: (float) $plan->getSellTargetPercent(),
            coreTargetPercent: (float) $plan->getCoreTargetPercent(),
            phaseThresholds: $plan->getPhaseThresholds(),
            positionSizing: PositionSizing::PERCENT,
            positionSize: self::POSITION_SIZE_PERCENT,
        );
    }

    /**
     * Empreinte des cours du LVC et du CAC : les simulations ne changent pas tant qu'elle reste la même. Elle change avec
     * une nouvelle séance, mais aussi avec une séance passée comblée ou corrigée.
     *
     * @return string|null Null tant qu'il n'y a aucune cotation
     *
     * @throws \DomainException si le LVC n'existe pas
     */
    public function quotesFingerprint(): ?string
    {
        $vehicle = $this->vehicle();

        return $this->quoteRepository->findFingerprint(array_filter([$vehicle, $vehicle->getUnderlying()]));
    }

    /**
     * Une simulation par année, de $firstYear à l'année de la dernière séance. Une année sans séance avant son 1er janvier
     * est ignorée.
     *
     * @return list<YearSimulation>
     *
     * @throws \DomainException si le LVC n'existe pas
     */
    public function run(SimulationParameters $parameters, int $firstYear = self::FIRST_YEAR): array
    {
        // Le mois précédent suffit pour trouver la séance de configuration de la première année
        $marketDays = $this->quoteRepository->findMarketDays($this->vehicle(), new \DateTimeImmutable(sprintf('%d-12-01', $firstYear - 1)));
        if ([] === $marketDays) {
            return [];
        }

        $lastYear = (int) $marketDays[\count($marketDays) - 1]->date->format('Y');
        $simulations = [];
        for ($year = $firstYear; $year <= $lastYear; ++$year) {
            $simulation = $this->simulateYear($parameters, $year, $marketDays);
            if (null !== $simulation) {
                $simulations[] = $simulation;
            }
        }

        return $simulations;
    }

    /**
     * @param list<MarketDay> $marketDays
     */
    private function simulateYear(SimulationParameters $parameters, int $year, array $marketDays): ?YearSimulation
    {
        $start = new \DateTimeImmutable(sprintf('%d-01-01', $year));
        $setupDay = null;
        $followingDays = [];
        foreach ($marketDays as $marketDay) {
            if ($marketDay->date < $start) {
                $setupDay = $marketDay;
            } else {
                $followingDays[] = $marketDay;
            }
        }
        if (null === $setupDay || [] === $followingDays) {
            return null;
        }

        $days = [$setupDay, ...$followingDays];
        $cac = $this->heldValues($days, static fn (MarketDay $day): float => (float) $day->underlying->close, $parameters->initialCapital);
        $lvc = $this->heldValues($days, static fn (MarketDay $day): float => (float) $day->vehicle->close, $parameters->initialCapital);

        try {
            $result = $this->simulator->simulate($parameters, $setupDay, $followingDays);
        } catch (\DomainException $e) {
            return new YearSimulation($year, $setupDay->date, [], $cac, $lvc, $e->getMessage());
        }

        $strategy = [$setupDay->date->format('Y-m-d') => round($parameters->initialCapital, 2)];
        foreach ($result->points as $point) {
            $strategy[$point->date->format('Y-m-d')] = round($point->equity, 2);
        }

        return new YearSimulation(
            year: $year,
            setupDate: $setupDay->date,
            strategy: $strategy,
            cac: $cac,
            lvc: $lvc,
            buyCount: $result->buyCount(),
            saleCount: $result->saleCount(),
            fees: round($result->fees(), 2),
            refusedDayCount: $result->refusedDayCount,
        );
    }

    /**
     * Valeur d'un placement acheté à la clôture de la première séance, puis conservé.
     *
     * @param non-empty-list<MarketDay>  $days
     * @param callable(MarketDay): float $close
     *
     * @return array<string, float>
     */
    private function heldValues(array $days, callable $close, float $initialValue): array
    {
        $firstClose = $close($days[0]);
        $values = [];
        foreach ($days as $day) {
            $values[$day->date->format('Y-m-d')] = round($initialValue * $close($day) / $firstClose, 2);
        }

        return $values;
    }

    private function vehicle(): Instrument
    {
        return $this->instrumentRepository->findOneBy(['symbol' => self::VEHICLE_SYMBOL])
            ?? throw new \DomainException(sprintf("L'instrument %s n'existe pas : importez ses cours avant de lancer la simulation.", self::VEHICLE_SYMBOL));
    }
}
