<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Performance;

use App\Engine\SaleProcessor;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\SaleCategory;
use App\Repository\ExecutionRepository;
use App\Repository\LineRepository;
use App\Service\ManualPosition;
use App\Service\ManualSale;
use App\Service\ManualTrade;
use App\Service\Performance\SalePerformance;
use App\Service\Performance\SalePerformanceCalculator;
use App\Service\PlanValuator;
use App\Tests\Integration\Engine\EngineTestCase;

/**
 * Les frais sont ceux de la grille du courtier, sauf mention contraire.
 */
final class SalePerformanceCalculatorTest extends EngineTestCase
{
    private SalePerformanceCalculator $calculator;
    private ManualTrade $manualTrade;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->calculator = new SalePerformanceCalculator($container->get(ExecutionRepository::class), $container->get(LineRepository::class));
        $this->manualTrade = $container->get(ManualTrade::class);
    }

    public function testSansVenteLaListeEstVide(): void
    {
        $this->buy(40, 20.0);

        self::assertSame([], $this->calculator->calculate($this->plan));
    }

    /**
     * Le PRU du plan est de 18,60 €, mais la ligne a été payée 20 € : son gain part de son propre prix d'achat.
     */
    public function testCompareLaVenteALAchatDeSaLigneEtNonAuPru(): void
    {
        $this->buy(100, 18.0, isCore: true);
        $line = $this->buy(40, 20.0, '2026-10-01');
        $this->manualTrade->sellLine($line, $this->sale(40, 21.5));

        $performances = $this->calculate();

        self::assertCount(1, $performances);
        $performance = $performances[0];
        self::assertSame(SaleCategory::TRADING, $performance->category);
        self::assertSame([40, 20.0, 21.5, 800.0], [$performance->quantity, $performance->buyPrice, $performance->salePrice, $performance->cost]);
        self::assertSame(['2026-10-01', '2026-12-10', 70], [$performance->buyDate->format('Y-m-d'), $performance->saleDate->format('Y-m-d'), $performance->holdingDays()]);
        // 860 − 800 − 1,90 − 1,90 €
        self::assertEqualsWithDelta(56.20, $performance->gain(), 1e-6);
    }

    public function testUneVentePartielleNePrendQueSaPartDuCoutEtDesFrais(): void
    {
        $line = $this->buy(40, 20.0);
        $this->manualTrade->sellLine($line, $this->sale(10, 21.5, '2026-12-09'));
        $this->manualTrade->sellLine($line, $this->sale(30, 22.0));

        $performances = $this->calculate();

        // Des plus récentes aux plus anciennes
        self::assertSame([30, 10], array_map(static fn (SalePerformance $performance): int => $performance->quantity, $performances));
        self::assertSame([600.0, 200.0], array_map(static fn (SalePerformance $performance): float => $performance->cost, $performances));
        self::assertEqualsWithDelta(1.425, $performances[0]->purchaseFees, 1e-9);
        self::assertEqualsWithDelta(0.475, $performances[1]->purchaseFees, 1e-9);
    }

    /**
     * 40 parts à 20 €, vendues en phase 2 à 24 € : 33 parts remboursent le capital, 7 sont gratuites.
     */
    public function testLaVenteDePhase2PorteToutLeCapitalEtSesPartsDeviennentGratuites(): void
    {
        $this->plan->getPortfolio()?->setInitialCapital('2500.00');
        $this->entityManager->flush();
        $this->buy(40, 20.0);
        $this->sellAtTarget();
        $this->manualTrade->sellCore($this->plan, $this->sale(7, 26.0));

        [$remainder, $recovery] = $this->calculate();

        self::assertSame([SaleCategory::CAPITAL_RECOVERY, 33, 7, 800.0], [$recovery->category, $recovery->quantity, $recovery->freeShares, $recovery->cost]);
        self::assertEqualsWithDelta(-11.80, $recovery->gain(), 1e-6);
        self::assertTrue($recovery->isWinning());

        self::assertSame([SaleCategory::REMAINDER, 7, 0, 0.0, 0.0], [$remainder->category, $remainder->quantity, $remainder->freeShares, $remainder->cost, $remainder->purchaseFees]);
        // 182 € de vente, moins 0,91 € de frais ; la hausse se mesure depuis l'achat d'origine
        self::assertEqualsWithDelta(181.09, $remainder->gain(), 1e-6);
        self::assertEqualsWithDelta(30.0, $remainder->pricePerformance(), 1e-6);
        self::assertSame('2026-10-01', $remainder->buyDate->format('Y-m-d'));
    }

    public function testUneVenteManuelleAvantLaPhase2ResteUneVenteDeTrading(): void
    {
        $this->plan->getPortfolio()?->setInitialCapital('2500.00');
        $this->entityManager->flush();
        $line = $this->buy(40, 20.0);
        $this->manualTrade->sellLine($line, $this->sale(5, 21.5, '2026-12-03'));
        $this->sellAtTarget();

        [$recovery, $manual] = $this->calculate();

        self::assertSame([SaleCategory::TRADING, 5, 0, 100.0], [$manual->category, $manual->quantity, $manual->freeShares, $manual->cost]);
        // 700 € de capital restant : 29 parts vendues et 6 gratuites
        self::assertSame([SaleCategory::CAPITAL_RECOVERY, 29, 6, 700.0], [$recovery->category, $recovery->quantity, $recovery->freeShares, $recovery->cost]);
    }

    /**
     * Les gains par vente et la plus-value au PRU se répartissent différemment, mais se rejoignent une fois tout vendu.
     */
    public function testLaSommeDesGainsRejointLaPlusValueFiscaleUneFoisToutVendu(): void
    {
        $this->plan->getPortfolio()?->setInitialCapital('4000.00');
        $this->entityManager->flush();
        $this->buy(30, 18.0, '2026-06-15', isCore: true);
        $this->buy(20, 23.0, '2026-07-01', isCore: true);
        $this->buy(40, 20.0);
        $this->sellAtTarget();

        self::assertNotEqualsWithDelta($this->fiscalGain(), $this->totalGain(), 1.0);

        $this->manualTrade->sellCore($this->plan, $this->sale(57, 25.0));

        // Les lignes CORE d'un même ordre n'ont pas d'ordre garanti entre elles
        self::assertEqualsCanonicalizing(['remainder', 'core', 'core', 'capital_recovery'], array_map(static fn (SalePerformance $performance): string => $performance->category->value, $this->calculate()));
        self::assertEqualsWithDelta($this->fiscalGain(), $this->totalGain(), 1e-6);
    }

    public function testUneCorrectionDuPrixDAchatSeRepercute(): void
    {
        $line = $this->buy(40, 20.0);
        $this->manualTrade->sellLine($line, $this->sale(40, 21.5));

        $this->manualTrade->correctPurchasePrice($line, 19.5);

        self::assertEqualsWithDelta(76.20, $this->calculate()[0]->gain(), 1e-6);
    }

    /**
     * La mémoire de Doctrine est vidée : les ventes et leurs achats sont relus en base, comme dans l'application.
     *
     * @return list<SalePerformance>
     */
    private function calculate(): array
    {
        $planId = $this->plan->getId();
        $this->entityManager->clear();
        $this->plan = $this->entityManager->find(TradingPlan::class, $planId) ?? self::fail('Le plan doit exister.');

        return $this->calculator->calculate($this->plan);
    }

    private function totalGain(): float
    {
        return array_sum(array_map(static fn (SalePerformance $performance): float => $performance->gain(), $this->calculate()));
    }

    private function fiscalGain(): float
    {
        return self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 25.0, new \DateTimeImmutable('2026-12-10'))->realizedPnl;
    }

    private function buy(int $quantity, float $price, string $date = '2026-10-01', bool $isCore = false): Line
    {
        return $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable($date), $quantity, $price, 7800.0, $isCore));
    }

    private function sale(int $quantity, float $price, string $date = '2026-12-10'): ManualSale
    {
        return new ManualSale(new \DateTimeImmutable($date), $quantity, $price, 8100.0);
    }

    /**
     * Le moteur vend la ligne de trading à sa cible de 24 €, le 04/12/2026.
     */
    private function sellAtTarget(): void
    {
        $sold = self::getContainer()->get(SaleProcessor::class)->process($this->plan, $this->marketDay(vehicleClose: 23, vehicleHigh: 24));
        self::assertCount(1, $sold);
    }
}
