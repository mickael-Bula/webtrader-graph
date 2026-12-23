<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Dashboard;

use App\Entity\CashMovement;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\User;
use App\Enum\CashMovementType;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\Phase;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\Dashboard\Dashboard;
use App\Service\Dashboard\DashboardData;
use App\Service\Dashboard\HeldLine;
use App\Tests\Integration\Engine\EngineTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Dernière séance le 4 décembre : LVC à 25 €.
 */
final class DashboardDataTest extends EngineTestCase
{
    private Cycle $cycle;
    private int $rank = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $marketDay = $this->marketDay(vehicleClose: 25);
        $vehicle = $this->plan->getVehicle() ?? self::fail();
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($vehicle->getUnderlying() ?? self::fail(), [$marketDay->underlying]);
        $quoteRepository->upsert($vehicle, [$marketDay->vehicle]);

        $this->cycle = (new Cycle())->setEntrypoint('7520')->setReferenceHigh('8000')->setStatus(CycleStatus::RUNNING)->setIsActive(false);
        $this->plan->addCycle($this->cycle);
        $this->entityManager->flush();
    }

    public function testSansPortefeuilleIlNYAPasDeDashboard(): void
    {
        $user = (new User())->setEmail('nouveau@example.com')->setPassword('inutilisé');
        $this->entityManager->persist($user);

        self::assertNull($this->dashboardData()->build($user));
    }

    public function testSansCotationIlNYAPasDeDashboard(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM quote');

        self::assertNull($this->dashboardData()->build($this->reloadedUser()));
    }

    public function testSepareLesLignesCoreEtDeTrading(): void
    {
        $core = $this->hold(40, 20, '2026-12-01', isCore: true);
        $trading = $this->hold(30, 22, '2026-12-02');

        $dashboard = $this->build();

        self::assertSame([$core->getId()], $this->ids($dashboard->core->lines));
        self::assertSame([$trading->getId()], $this->ids($dashboard->tradingLines));
        self::assertSame(2, $dashboard->heldLineCount());
        self::assertSame('2026-12-04', $dashboard->marketDay->date->format('Y-m-d'));
    }

    public function testValoriseChaqueLigneALaDerniereCloture(): void
    {
        $this->hold(30, 22, '2026-12-02');

        $held = $this->build()->tradingLines[0];

        self::assertSame('2026-12-02', $held->buyDate->format('Y-m-d'));
        self::assertSame(22.0, $held->buyPrice);
        self::assertSame(750.0, $held->value());
        self::assertEqualsWithDelta(90, $held->unrealizedPnl(), 1e-9);
        self::assertEqualsWithDelta(13.636363, $held->unrealizedPnlPercent(), 1e-6);
    }

    /**
     * 40 parts à 20 € et 10 à 30 € : PRU de 22 €.
     */
    public function testResumeLeLotCore(): void
    {
        $this->hold(40, 20, '2026-12-01', isCore: true);
        $this->hold(10, 30, '2026-12-02', isCore: true);

        $core = $this->build()->core;

        self::assertSame(50, $core->quantity());
        self::assertEqualsWithDelta(22, $core->pru(), 1e-9);
        self::assertEqualsWithDelta(1250, $core->value(), 1e-9);
        self::assertEqualsWithDelta(150, $core->unrealizedPnl(), 1e-9);
        self::assertEqualsWithDelta(13.636363, $core->unrealizedPnlPercent(), 1e-6);
    }

    public function testUnReliquatCoreReprendLAchatDeSaLigneDOrigine(): void
    {
        // 40 parts achetées 20 €, dont 33 vendues 24 €
        $parent = $this->hold(40, 20, '2026-12-01');
        $parent->setStatus(LineStatus::CLOSED)->setQuantity(0)->setSoldQuantity(33);
        $parent->addExecution((new Execution())->setSide(ExecutionSide::SELL)->setQuantity(33)->setPrice('24')->setPruBefore('20')->setRealizedPnl('132')->setTradeDate(new \DateTimeImmutable('2026-12-03')));
        $remainder = (new Line())->setParentLine($parent)->setIsCore(true)->setStatus(LineStatus::RUNNING)->setUnderlyingBuyLimit('7520')->setInitialQuantity(7)->setQuantity(7);
        $this->cycle->addLine($remainder);
        $this->entityManager->flush();

        $dashboard = $this->build();

        self::assertSame([], $dashboard->tradingLines);
        $held = $dashboard->core->lines[0];
        self::assertSame($remainder->getId(), $held->line->getId());
        self::assertSame('2026-12-01', $held->buyDate->format('Y-m-d'));
        self::assertSame(20.0, $held->buyPrice);
    }

    /**
     * Le PRU du lot CORE ne compte que les parts détenues ; celui du plan, tous les achats.
     */
    public function testLePruDuLotCoreDiffereDuPruDuPlan(): void
    {
        $this->hold(40, 20, '2026-12-01', isCore: true);
        $sold = $this->hold(40, 15, '2026-12-02');
        $sold->setStatus(LineStatus::CLOSED)->setQuantity(0)->setSoldQuantity(40);
        $sold->addExecution((new Execution())->setSide(ExecutionSide::SELL)->setQuantity(40)->setPrice('18')->setPruBefore('17.5')->setRealizedPnl('20')->setTradeDate(new \DateTimeImmutable('2026-12-03')));
        $this->entityManager->flush();

        $dashboard = $this->build();

        self::assertEqualsWithDelta(20, $dashboard->core->pru(), 1e-9);
        self::assertEqualsWithDelta(17.5, $dashboard->valuation->pru, 1e-9);
        self::assertEqualsWithDelta(300, $dashboard->valuation->unrealizedPnl, 1e-9);
        self::assertEqualsWithDelta(300 / 700 * 100, $dashboard->unrealizedPnlPercent(), 1e-9);
    }

    public function testListeLesOrdresEnAttente(): void
    {
        $this->hold(40, 20, '2026-12-01');
        $waiting = (new Line())->setRank(++$this->rank)->setUnderlyingBuyLimit('7360')->setVehicleBuyLimit('18.4800')->setInitialQuantity(41);
        $this->cycle->addLine($waiting);
        $this->entityManager->flush();

        $dashboard = $this->build();

        self::assertSame([$waiting->getId()], array_map(static fn (Line $line): ?int => $line->getId(), $dashboard->pendingOrders));
        self::assertSame(1, $dashboard->heldLineCount());
    }

    /**
     * Un apport daté d'aujourd'hui, après la dernière séance cotée, compte dans les espèces du dashboard.
     */
    public function testCompteLesApportsEtRetraitsJusquAAujourdHui(): void
    {
        $portfolio = $this->plan->getPortfolio() ?? self::fail();
        $portfolio->addCashMovement((new CashMovement())->setType(CashMovementType::DEPOSIT)->setAmount('1000.00')->setValueDate(new \DateTimeImmutable('today')));
        $portfolio->addCashMovement((new CashMovement())->setType(CashMovementType::WITHDRAWAL)->setAmount('200.00')->setValueDate(new \DateTimeImmutable('today')));
        foreach ($portfolio->getCashMovements() as $movement) {
            $this->entityManager->persist($movement);
        }
        $this->entityManager->flush();

        $dashboard = $this->build();

        self::assertSame('2026-12-04', $dashboard->marketDay->date->format('Y-m-d'));
        self::assertSame(8300.0, $dashboard->valuation->cash);
    }

    /**
     * Ligne de 30 parts achetées 22 €, cible à 26,40 € : seul le nombre de parts CORE, achetées 20 €, change la phase.
     */
    #[DataProvider('expectedSales')]
    public function testPrevoitLesPartsARevendreSelonLaPhase(int $coreQuantity, Phase $phase, int $sold, int $kept, int $soldCore): void
    {
        $this->hold($coreQuantity, 20, '2026-12-01', isCore: true);
        $this->hold(30, 22, '2026-12-02');

        $dashboard = $this->build();
        $sale = $dashboard->tradingLines[0]->expectedSale;

        self::assertSame($phase, $dashboard->valuation->phase);
        self::assertNotNull($sale);
        self::assertSame([$sold, $kept, $soldCore], [$sale->decision->soldQuantity, $sale->decision->keptQuantity, $sale->decision->soldCoreQuantity]);
        self::assertSame($phase, $sale->phaseAtTarget);
        self::assertFalse($sale->changesAtTarget());
    }

    /**
     * @return iterable<string, array{int, Phase, int, int, int}>
     */
    public static function expectedSales(): iterable
    {
        yield 'phase 1 : la ligne est conservée' => [40, Phase::ONE, 0, 0, 0];
        yield 'phase 2 : 660 / 26,40 = 25 parts, 5 vont au CORE' => [60, Phase::TWO, 25, 5, 0];
        yield 'phase 3 : toute la ligne' => [150, Phase::THREE, 30, 0, 0];
        // Exposition de 7 920 € pour une limite de 7 020 € : 900 / 26,40 = 34,1, soit 35 parts
        yield 'phase 4 : toute la ligne et 5 parts CORE' => [270, Phase::FOUR, 30, 0, 5];
    }

    /**
     * Exposition de 48,8 % à 25 €, et de 50,2 % à la cible de 26,40 € : la vente se ferait en phase 3.
     */
    public function testSignaleUneQuantiteQuiChangeALaCible(): void
    {
        $this->hold(131, 20, '2026-12-01', isCore: true);
        $this->hold(30, 22, '2026-12-02');

        $dashboard = $this->build();
        $sale = $dashboard->tradingLines[0]->expectedSale;

        self::assertSame(Phase::TWO, $dashboard->valuation->phase);
        self::assertNotNull($sale);
        self::assertSame(25, $sale->decision->soldQuantity);
        self::assertSame(Phase::THREE, $sale->phaseAtTarget);
        self::assertSame(30, $sale->decisionAtTarget->soldQuantity);
        self::assertTrue($sale->changesAtTarget());
    }

    /**
     * Cible de 24 € déjà dépassée par le cours de 25 € : 600 / 25 = 24 parts, et non 600 / 24 = 25.
     */
    public function testUneCibleDepasseeSeCalculeAuDernierCours(): void
    {
        $this->hold(60, 20, '2026-12-01', isCore: true);
        $this->hold(30, 20, '2026-12-02');

        self::assertSame(24, $this->build()->tradingLines[0]->expectedSale?->decision->soldQuantity);
    }

    public function testSansCibleAucuneVenteNEstPrevue(): void
    {
        $this->hold(60, 20, '2026-12-01', isCore: true);
        $this->hold(30, 22, '2026-12-02')->setVehicleSellTarget(null);
        $this->entityManager->flush();

        $dashboard = $this->build();

        self::assertNull($dashboard->core->lines[0]->expectedSale);
        self::assertNull($dashboard->tradingLines[0]->expectedSale);
    }

    /**
     * Portefeuille créé le 1er décembre : départ le 30 novembre, avec le CAC à 7 500. 30 parts achetées 22 € le 2 décembre
     * valent 25 € à la dernière séance : le portefeuille passe de 7 500 à 7 590 €, soit +1,2 %, et le CAC à 8 000 (+6,67 %).
     */
    public function testComparePortefeuilleEtIndice(): void
    {
        $this->createdOn('2026-12-01');
        $cac = $this->plan->getVehicle()?->getUnderlying() ?? self::fail();
        self::getContainer()->get(QuoteRepository::class)->upsert($cac, [new QuoteData(new \DateTimeImmutable('2026-11-30'), 7500, 7500, 7500, 7500)]);
        $this->hold(30, 22, '2026-12-02');

        $period = $this->build()->periodPerformance;

        self::assertNotNull($period);
        self::assertSame(['2026-11-30', '2026-12-04'], [$period->startDate->format('Y-m-d'), $period->endDate->format('Y-m-d')]);
        self::assertEqualsWithDelta(90.0, $period->gain, 1e-6);
        self::assertEqualsWithDelta(1.2, $period->portfolioPercent, 1e-6);
        self::assertEqualsWithDelta(8000 / 7500 * 100 - 100, $period->indexPercent, 1e-6);
    }

    public function testSansCoursDeLIndiceAuDepartLaComparaisonEstAbsente(): void
    {
        // Le jeu de base n'a que le cours de la dernière séance
        $this->createdOn('2026-11-20');

        self::assertNull($this->build()->periodPerformance);
    }

    /**
     * La date de création est celle de l'horloge : on la fixe pour que l'essai ne dépende pas du jour où il tourne.
     */
    private function createdOn(string $date): void
    {
        $portfolio = $this->plan->getPortfolio() ?? self::fail();
        (new \ReflectionProperty($portfolio, 'createdAt'))->setValue($portfolio, new \DateTimeImmutable($date.' 12:00'));
        $this->entityManager->flush();
    }

    private function build(): Dashboard
    {
        return $this->dashboardData()->build($this->reloadedUser()) ?? self::fail('Le dashboard est absent.');
    }

    /**
     * Relit en base le propriétaire du plan, comme le ferait une nouvelle requête.
     */
    private function reloadedUser(): User
    {
        $id = $this->plan->getPortfolio()?->getOwner()?->getId();
        $this->entityManager->clear();

        return $this->entityManager->find(User::class, $id) ?? self::fail();
    }

    private function dashboardData(): DashboardData
    {
        return self::getContainer()->get(DashboardData::class);
    }

    private function hold(int $quantity, float $price, string $date, bool $isCore = false): Line
    {
        $line = (new Line())
            ->setRank(++$this->rank)
            ->setUnderlyingBuyLimit('7520')
            ->setStatus(LineStatus::RUNNING)
            ->setIsCore($isCore)
            ->setInitialQuantity($quantity)
            ->setQuantity($quantity)
            ->setVehicleSellTarget($isCore ? null : number_format($price * 1.2, 4, '.', ''));
        $line->addExecution((new Execution())->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice((string) $price)->setTradeDate(new \DateTimeImmutable($date)));
        $this->cycle->addLine($line);
        $this->entityManager->flush();

        return $line;
    }

    /**
     * @param list<HeldLine> $lines
     *
     * @return list<int|null>
     */
    private function ids(array $lines): array
    {
        return array_map(static fn (HeldLine $held): ?int => $held->line->getId(), $lines);
    }
}
