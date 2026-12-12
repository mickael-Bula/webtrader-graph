<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dashboard;

use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\BrokerOrderState;
use App\Enum\Phase;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use App\Service\Dashboard\BrokerOrder;
use App\Service\Dashboard\CoreSummary;
use App\Service\Dashboard\Dashboard;
use App\Service\PlanValuation;
use PHPUnit\Framework\TestCase;

/**
 * Plan d'une base de 10 000 €, seuils de phase à 25, 50 et 75 %.
 */
final class DashboardTest extends TestCase
{
    public function testEnPhase1IndiqueLExpositionQuiManqueAvantLaPhase2(): void
    {
        $dashboard = $this->dashboard(exposureValue: 1800, phase: Phase::ONE);

        self::assertSame(25, $dashboard->nextThreshold());
        self::assertEqualsWithDelta(700, $dashboard->exposureToNextPhase(), 1e-9);
        self::assertNull($dashboard->exposureAboveLastThreshold());
    }

    public function testEnPhase3LeProchainSeuilEstLeDernier(): void
    {
        $dashboard = $this->dashboard(exposureValue: 6000, phase: Phase::THREE);

        self::assertSame(75, $dashboard->nextThreshold());
        self::assertEqualsWithDelta(1500, $dashboard->exposureToNextPhase(), 1e-9);
    }

    public function testEnPhase4IndiqueLExpositionAAlleger(): void
    {
        $dashboard = $this->dashboard(exposureValue: 8200, phase: Phase::FOUR);

        self::assertNull($dashboard->nextThreshold());
        self::assertNull($dashboard->exposureToNextPhase());
        self::assertEqualsWithDelta(700, $dashboard->exposureAboveLastThreshold(), 1e-9);
    }

    public function testSuitLesSeuilsDuPlan(): void
    {
        $plan = (new TradingPlan())->setPhaseThresholds([20, 40, 60]);

        $dashboard = $this->dashboard(exposureValue: 4500, phase: Phase::THREE, plan: $plan);

        self::assertSame(60, $dashboard->nextThreshold());
        self::assertEqualsWithDelta(1500, $dashboard->exposureToNextPhase(), 1e-9);
    }

    public function testLExpositionDejaAuSeuilNeDonneJamaisUnMontantNegatif(): void
    {
        // Arrondi de l'exposition : la phase est déjà la suivante, mais le montant ne doit pas être négatif
        $dashboard = $this->dashboard(exposureValue: 2500.004, phase: Phase::ONE);

        self::assertSame(0.0, $dashboard->exposureToNextPhase());
    }

    public function testCompareLeCoreASaCible(): void
    {
        $below = $this->dashboard(exposureValue: 3000, phase: Phase::TWO, coreValue: 2000);
        $reached = $this->dashboard(exposureValue: 3000, phase: Phase::TWO, coreValue: 2500);

        self::assertEqualsWithDelta(20, $below->corePercent(), 1e-9);
        self::assertSame(25.0, $below->coreTargetPercent());
        self::assertTrue($below->isCoreBelowTarget());
        self::assertFalse($reached->isCoreBelowTarget());
    }

    public function testSansBaseLaPartDuCoreEstNulle(): void
    {
        self::assertSame(0.0, $this->dashboard(exposureValue: 0, phase: Phase::ONE, base: 0)->corePercent());
    }

    public function testLeDisponibleDeduitLesOrdresEnAttente(): void
    {
        $orders = [
            (new Line())->setInitialQuantity(35)->setVehicleBuyLimit('21.2500'),
            (new Line())->setInitialQuantity(37)->setVehicleBuyLimit('20.2400'),
        ];

        $dashboard = $this->dashboard(exposureValue: 3000, phase: Phase::TWO, pendingOrders: $orders);

        self::assertEqualsWithDelta(3000, $dashboard->securitiesValue(), 1e-9);
        self::assertEqualsWithDelta(1492.63, $dashboard->pendingOrdersAmount(), 1e-9);
        self::assertEqualsWithDelta(7000 - 1492.63, $dashboard->availableCash(), 1e-9);
    }

    public function testLeDisponibleDeduitAussiLesOrdresAAnnulerAuMontantSaisi(): void
    {
        $pending = (new Line())->setInitialQuantity(35)->setVehicleBuyLimit('21.2500');
        // Saisi à 40 parts à 18 €, recalculé à 17,50 € depuis : le courtier bloque le montant saisi
        $toCancel = (new Line())->setInitialQuantity(40)->setVehicleBuyLimit('18.0000')->markPlaced(new \DateTimeImmutable('2027-03-04'))->setVehicleBuyLimit('17.5000');

        $dashboard = $this->dashboard(exposureValue: 3000, phase: Phase::TWO, pendingOrders: [$pending], brokerOrders: [new BrokerOrder($toCancel, BrokerOrderState::TO_CANCEL), new BrokerOrder($pending, BrokerOrderState::TO_PLACE)]);

        self::assertSame([$toCancel], $dashboard->ordersToCancel());
        self::assertEqualsWithDelta(720.0, $dashboard->ordersToCancelAmount(), 1e-9);
        self::assertEqualsWithDelta(743.75 + 720.0, $dashboard->blockedAmount(), 1e-9);
        self::assertEqualsWithDelta(7000 - 743.75 - 720.0, $dashboard->availableCash(), 1e-9);
    }

    public function testLeDisponibleDeduitLesFraisEstimesDesOrdres(): void
    {
        $pending = (new Line())->setInitialQuantity(35)->setVehicleBuyLimit('21.2500');

        $dashboard = $this->dashboard(exposureValue: 3000, phase: Phase::TWO, pendingOrders: [$pending], orderFees: 1.90);

        self::assertEqualsWithDelta(743.75, $dashboard->pendingOrdersAmount(), 1e-9);
        self::assertEqualsWithDelta(743.75 + 1.90, $dashboard->blockedAmount(), 1e-9);
        self::assertEqualsWithDelta(7000 - 743.75 - 1.90, $dashboard->availableCash(), 1e-9);
    }

    public function testSansOrdreToutesLesEspecesSontDisponibles(): void
    {
        $dashboard = $this->dashboard(exposureValue: 3000, phase: Phase::TWO);

        self::assertSame(0.0, $dashboard->pendingOrdersAmount());
        self::assertEqualsWithDelta(7000, $dashboard->availableCash(), 1e-9);
    }

    /**
     * @param list<Line>        $pendingOrders
     * @param list<BrokerOrder> $brokerOrders
     */
    private function dashboard(float $exposureValue, Phase $phase, float $coreValue = 0, float $base = 10000, ?TradingPlan $plan = null, array $pendingOrders = [], array $brokerOrders = [], float $orderFees = 0.0): Dashboard
    {
        $date = new \DateTimeImmutable('2026-12-04');
        $quote = new QuoteData($date, 25, 25, 25, 25);
        $valuation = new PlanValuation(
            cash: $base - $exposureValue,
            equity: $base,
            base: $base,
            quantity: (int) ($exposureValue / 25),
            coreQuantity: (int) ($coreValue / 25),
            pru: 20,
            exposureValue: $exposureValue,
            coreValue: $coreValue,
            exposurePercent: $base > 0 ? $exposureValue / $base * 100 : 0,
            phase: $phase,
            realizedPnl: 0,
            unrealizedPnl: 0,
        );

        return new Dashboard($plan ?? new TradingPlan(), new MarketDay($date, $quote, $quote), $valuation, new CoreSummary([]), [], $pendingOrders, [], $brokerOrders, orderFees: $orderFees);
    }
}
