<?php

declare(strict_types=1);

namespace App\Tests\Integration\Simulation;

use App\Broker\BrokerageFeeCalculator;
use App\Entity\Instrument;
use App\Enum\InstrumentType;
use App\MarketData\QuoteData;
use App\Repository\InstrumentRepository;
use App\Repository\QuoteRepository;
use App\Simulation\SimulationRunner;
use App\Simulation\StrategySimulator;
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
 * CAC et LVC en base, et calcul des simulations construit avec les services du moteur.
 */
abstract class SimulationTestCase extends KernelTestCase
{
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Le conteneur intègre le simulateur et le calcul par année à leur seul utilisateur : ils sont construits ici.
     */
    protected function runner(): SimulationRunner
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

    /**
     * @return array{Instrument, Instrument} CAC et LVC
     */
    protected function instruments(): array
    {
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $this->entityManager->persist($cac);
        $this->entityManager->persist($lvc);
        $this->entityManager->flush();

        return [$cac, $lvc];
    }

    /**
     * Crée le CAC et le LVC, et enregistre leurs cotations. Chaque séance ouvre, monte et descend à sa clôture.
     *
     * @param array<string, array{int|float, float}> $closes Clôtures du CAC et du LVC, par date (Y-m-d)
     *
     * @return array{Instrument, Instrument} CAC et LVC
     */
    protected function importQuotes(array $closes): array
    {
        [$cac, $lvc] = $this->instruments();
        $this->upsertQuotes($cac, $lvc, $closes);

        return [$cac, $lvc];
    }

    /**
     * @param array<string, array{int|float, float}> $closes Clôtures du CAC et du LVC, par date (Y-m-d)
     */
    protected function upsertQuotes(Instrument $cac, Instrument $lvc, array $closes): void
    {
        $cacQuotes = [];
        $lvcQuotes = [];
        foreach ($closes as $date => [$cacClose, $lvcClose]) {
            $tradingDate = new \DateTimeImmutable($date);
            $cacQuotes[] = new QuoteData($tradingDate, $cacClose, $cacClose, $cacClose, $cacClose);
            $lvcQuotes[] = new QuoteData($tradingDate, $lvcClose, $lvcClose, $lvcClose, $lvcClose);
        }

        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($cac, $cacQuotes);
        $quoteRepository->upsert($lvc, $lvcQuotes);
    }
}
