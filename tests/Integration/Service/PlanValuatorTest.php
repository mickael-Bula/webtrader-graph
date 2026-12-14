<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\CashMovement;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CashMovementType;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\Enum\Phase;
use App\MarketData\QuoteData;
use App\Repository\CashMovementRepository;
use App\Repository\ExecutionRepository;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Strategy\HoldingCalculator;
use App\Strategy\PhaseResolver;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Portefeuille de 10 000 €, avec un plan LVC à 100 %.
 */
final class PlanValuatorTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private QuoteRepository $quoteRepository;
    private PlanValuator $planValuator;
    private Portfolio $portfolio;
    private TradingPlan $plan;
    private Cycle $cycle;
    private int $rank = 0;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->quoteRepository = $container->get(QuoteRepository::class);
        $this->planValuator = new PlanValuator(
            $container->get(ExecutionRepository::class),
            $container->get(LineRepository::class),
            $container->get(CashMovementRepository::class),
            $this->quoteRepository,
            new HoldingCalculator(),
            new PhaseResolver(),
        );

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $this->portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('10000.00')->setAccountType(AccountType::PEA);
        $user->addPortfolio($this->portfolio);
        $this->entityManager->persist($user);
        $this->entityManager->persist($this->portfolio);

        $this->plan = $this->addPlan('LVC.PA');
        $this->cycle = $this->addCycle($this->plan);
    }

    public function testPlanSansOperation(): void
    {
        $valuation = $this->valuate(40);

        self::assertSame(10000.0, $valuation->cash);
        self::assertSame(10000.0, $valuation->equity);
        self::assertSame(10000.0, $valuation->base);
        self::assertSame(0, $valuation->quantity);
        self::assertNull($valuation->pru);
        self::assertSame(0.0, $valuation->exposurePercent);
        self::assertSame(Phase::ONE, $valuation->phase);
        self::assertSame(0.0, $valuation->unrealizedPnl);
    }

    public function testPlanAvecAchatsEtVenteEtCore(): void
    {
        // 100 parts à 40 €, dont 60 de trading et 40 de CORE, puis 60 vendues à 48 € avec 5 € de frais
        $core = $this->addLine(40, isCore: true);
        $this->execute($core, ExecutionSide::BUY, 40, 40, '2026-12-01');
        $trading = $this->addLine(0, status: LineStatus::CLOSED);
        $this->execute($trading, ExecutionSide::BUY, 60, 40, '2026-12-01');
        $this->execute($trading, ExecutionSide::SELL, 60, 48, '2026-12-03', fees: '5.00');

        $valuation = $this->valuate(50);

        self::assertEqualsWithDelta(10000 - 4000 + 2880 - 5, $valuation->cash, 1e-6);
        self::assertSame(40, $valuation->quantity);
        self::assertSame(40, $valuation->coreQuantity);
        self::assertEqualsWithDelta(40, $valuation->pru, 1e-6);
        self::assertEqualsWithDelta(2000, $valuation->exposureValue, 1e-6);
        self::assertEqualsWithDelta(2000, $valuation->coreValue, 1e-6);
        self::assertEqualsWithDelta(10875, $valuation->equity, 1e-6);
        self::assertEqualsWithDelta(475, $valuation->realizedPnl, 1e-6);
        self::assertEqualsWithDelta(400, $valuation->unrealizedPnl, 1e-6);
    }

    public function testValuateAtSansOperationPosterieureDonneLeResultatDeValuate(): void
    {
        $core = $this->addLine(40, isCore: true);
        $this->execute($core, ExecutionSide::BUY, 40, 40, '2026-12-01');
        $trading = $this->addLine(0, status: LineStatus::CLOSED);
        $this->execute($trading, ExecutionSide::BUY, 60, 40, '2026-12-01');
        $this->execute($trading, ExecutionSide::SELL, 60, 48, '2026-12-03', fees: '5.00');

        $current = $this->valuate(50);
        $atDate = $this->valuateAt(50, '2026-12-04');

        self::assertEquals($current, $atDate);
    }

    /**
     * Le CORE de 40 parts à 40 € et 20 parts de trading à 50 € sont achetés les 1er et 3 décembre ; 10 parts du CORE sont
     * vendues le 5, et 10 autres parts CORE achetées le 8.
     */
    public function testValuateAtIgnoreLesOperationsPosterieuresALaDate(): void
    {
        $coreA = $this->addLine(30, isCore: true);
        $this->execute($coreA, ExecutionSide::BUY, 40, 40, '2026-12-01');
        $this->execute($coreA, ExecutionSide::SELL, 10, 50, '2026-12-05');
        $trading = $this->addLine(20);
        $this->execute($trading, ExecutionSide::BUY, 20, 50, '2026-12-03');
        $coreB = $this->addLine(10, isCore: true);
        $this->execute($coreB, ExecutionSide::BUY, 10, 60, '2026-12-08');
        $this->entityManager->flush();

        $beforeSale = $this->valuateAt(50, '2026-12-04');

        self::assertSame([60, 40], [$beforeSale->quantity, $beforeSale->coreQuantity]);
        self::assertEqualsWithDelta(2600 / 60, $beforeSale->pru, 1e-6);
        self::assertEqualsWithDelta(10000 - 1600 - 1000, $beforeSale->cash, 1e-6);
        self::assertEqualsWithDelta(3000, $beforeSale->exposureValue, 1e-6);
        self::assertEqualsWithDelta(2000, $beforeSale->coreValue, 1e-6);
        self::assertEqualsWithDelta(10400, $beforeSale->equity, 1e-6);
        self::assertEqualsWithDelta(3000 / 10400 * 100, $beforeSale->exposurePercent, 1e-4);
        self::assertEqualsWithDelta(0.0, $beforeSale->realizedPnl, 1e-6);

        // Le jour de la vente, l'opération du jour compte : les opérations déjà saisies sont avant la nouvelle
        $afterSale = $this->valuateAt(50, '2026-12-05');

        self::assertSame([50, 30], [$afterSale->quantity, $afterSale->coreQuantity]);
        self::assertEqualsWithDelta(2600 / 60, $afterSale->pru, 1e-6);
        self::assertEqualsWithDelta(10000 - 1600 - 1000 + 500, $afterSale->cash, 1e-6);
        self::assertEqualsWithDelta(10 * (50 - 2600 / 60), $afterSale->realizedPnl, 1e-6);

        // L'état actuel du plan est celui de la fin : 60 parts, dont 40 de CORE
        $current = $this->valuate(50);
        self::assertSame([60, 40], [$current->quantity, $current->coreQuantity]);
        self::assertNotEquals($beforeSale->cash, $current->cash);
    }

    public function testValuateAtUnePhaseDifferenteDeLEtatActuel(): void
    {
        // 20 parts à 40 € le 1er, puis 200 parts à 40 € le 10 : 8 % d'exposition au 5, 88 % ensuite
        $first = $this->addLine(20);
        $this->execute($first, ExecutionSide::BUY, 20, 40, '2026-12-01');
        $second = $this->addLine(200);
        $this->execute($second, ExecutionSide::BUY, 200, 40, '2026-12-10');
        $this->entityManager->flush();

        $atDate = $this->valuateAt(40, '2026-12-05');
        $current = $this->planValuator->valuate($this->plan, 40, new \DateTimeImmutable('2026-12-11'));

        self::assertSame(Phase::ONE, $atDate->phase);
        self::assertEqualsWithDelta(800 / 10000 * 100, $atDate->exposurePercent, 1e-4);
        self::assertSame(Phase::FOUR, $current->phase);
    }

    public function testValuateAtCompteUnReliquatDontLaLigneDOrigineEstAchetee(): void
    {
        $origin = $this->addLine(0, status: LineStatus::CLOSED);
        $this->execute($origin, ExecutionSide::BUY, 40, 40, '2026-12-01');
        $this->execute($origin, ExecutionSide::SELL, 30, 48, '2026-12-03');
        $remainder = $this->addLine(10, isCore: true)->setParentLine($origin)->setInitialQuantity(10);
        $this->entityManager->flush();

        self::assertSame(0, $this->valuateAt(50, '2026-11-30')->quantity);
        self::assertSame([10, 10], [$this->valuateAt(50, '2026-12-03')->quantity, $this->valuateAt(50, '2026-12-03')->coreQuantity]);
        self::assertSame(10, $remainder->getQuantity());
    }

    public function testLaValeurEstLeCapitalPlusLesPlusValues(): void
    {
        $line = $this->addLine(17);
        $this->execute($line, ExecutionSide::BUY, 18, 40.83, '2026-12-01', fees: '1.99');
        $this->execute($line, ExecutionSide::SELL, 8, 49, '2026-12-02', fees: '1.99');
        $this->execute($line, ExecutionSide::BUY, 7, 38.37, '2026-12-03', fees: '1.99');

        $valuation = $this->valuate(43.21);

        self::assertEqualsWithDelta(10000 + $valuation->realizedPnl + $valuation->unrealizedPnl, $valuation->equity, 1e-6);
    }

    public function testLesOperationsSontRejoueesParDateEtNonParOrdreDeSaisie(): void
    {
        // Achat à 60 € saisi en premier, mais postérieur à la vente
        $line = $this->addLine(10);
        $this->execute($line, ExecutionSide::BUY, 5, 60, '2026-12-03');
        $this->execute($line, ExecutionSide::BUY, 10, 40, '2026-12-01');
        $this->execute($line, ExecutionSide::SELL, 5, 50, '2026-12-02');

        $valuation = $this->valuate(50);

        self::assertEqualsWithDelta(50, $valuation->realizedPnl, 1e-6);
        self::assertEqualsWithDelta(50, $valuation->pru, 1e-6);
    }

    public function testLesLignesCoreDUnCycleClotureComptent(): void
    {
        $this->cycle->setStatus(CycleStatus::CLOSED)->setIsActive(false);
        $this->execute($this->addLine(10, isCore: true), ExecutionSide::BUY, 10, 40, '2026-12-01');

        self::assertSame(10, $this->valuate(40)->coreQuantity);
    }

    public function testLesLignesEnAttenteNeComptentPas(): void
    {
        $this->addLine(18, status: LineStatus::WAITING);

        self::assertSame(0, $this->valuate(40)->quantity);
    }

    /**
     * L'achat se fait au cours de valorisation : la valeur du portefeuille reste de 10 000 €.
     */
    #[TestWith([24, Phase::ONE])]
    #[TestWith([25, Phase::TWO])]
    #[TestWith([49, Phase::TWO])]
    #[TestWith([50, Phase::THREE])]
    #[TestWith([75, Phase::FOUR])]
    public function testLaPhaseDependDeLExposition(int $quantity, Phase $expected): void
    {
        $this->execute($this->addLine($quantity), ExecutionSide::BUY, $quantity, 100, '2026-12-01');

        $valuation = $this->valuate(100);

        self::assertEqualsWithDelta($quantity, $valuation->exposurePercent, 1e-6);
        self::assertSame($expected, $valuation->phase);
    }

    public function testLesApportsEtRetraitsComptentAPartirDeLeurDate(): void
    {
        $this->move(CashMovementType::DEPOSIT, '2000.00', '2026-12-01');
        $this->move(CashMovementType::WITHDRAWAL, '500.00', '2026-12-04');
        $this->move(CashMovementType::DEPOSIT, '9999.00', '2026-12-05');

        self::assertSame(11500.0, $this->valuate(40)->cash);
    }

    /**
     * 90 parts de LVC à 100 € pour un portefeuille de 15 000 €, réparti entre deux plans (§ 8.2 de la doc des entités).
     */
    public function testUnPlanNeDisposeQueDeSaPartDuPortefeuille(): void
    {
        $this->portfolio->setInitialCapital('15000.00');
        $this->plan->setAllocationPercent('50.00');
        $other = $this->addPlan('LQQ.PA')->setAllocationPercent('50.00');
        $this->execute($this->addLine(90), ExecutionSide::BUY, 90, 100, '2026-12-01');

        $valuation = $this->valuate(100);
        self::assertEqualsWithDelta(7500, $valuation->base, 1e-6);
        self::assertEqualsWithDelta(120, $valuation->exposurePercent, 1e-6);
        self::assertSame(Phase::FOUR, $valuation->phase);

        // L'autre plan valorise le LVC à sa dernière clôture connue le 4 décembre
        $vehicle = $this->plan->getVehicle();
        self::assertNotNull($vehicle);
        $this->quoteRepository->upsert($vehicle, [
            new QuoteData(new \DateTimeImmutable('2026-12-02'), 90, 90, 90, 90),
            new QuoteData(new \DateTimeImmutable('2026-12-03'), 110, 110, 110, 110),
            new QuoteData(new \DateTimeImmutable('2026-12-05'), 130, 130, 130, 130),
        ]);
        $valuation = $this->valuate(20, $other);
        self::assertEqualsWithDelta(6000, $valuation->cash, 1e-6);
        self::assertEqualsWithDelta(6000 + 90 * 110, $valuation->equity, 1e-6);
        self::assertSame(0, $valuation->quantity);
        self::assertNull($valuation->pru);
        self::assertSame(Phase::ONE, $valuation->phase);
    }

    public function testEquityAtSansOperationEstLeCapital(): void
    {
        $this->entityManager->flush();

        // Aucune part détenue : aucune cotation n'est nécessaire
        self::assertSame(10000.0, $this->planValuator->equityAt($this->portfolio, new \DateTimeImmutable('2026-12-04')));
    }

    /**
     * 100 parts de LVC achetées le 1er décembre à 40 €, 20 parts de LQQ le 3 à 10 € et un apport de 2 000 € le 4.
     */
    public function testEquityAtValorisePartsEtEspecesDeTousLesPlansALaDate(): void
    {
        $other = $this->addPlan('LQQ.PA');
        $this->execute($this->addLine(100), ExecutionSide::BUY, 100, 40, '2026-12-01');
        $this->execute($this->addLine(20, cycle: $this->addCycle($other)), ExecutionSide::BUY, 20, 10, '2026-12-03');
        $this->move(CashMovementType::DEPOSIT, '2000.00', '2026-12-04');
        $this->entityManager->flush();
        $this->quote($this->plan, ['2026-11-30' => 38, '2026-12-02' => 50, '2026-12-10' => 60]);
        $this->quote($other, ['2026-12-03' => 12]);

        // Veille des achats : tout en espèces
        self::assertSame(10000.0, $this->equityAt('2026-11-30'));
        // Le 2 : 100 LVC à la clôture du jour, pas encore de LQQ
        self::assertEqualsWithDelta(10000 - 4000 + 5000, $this->equityAt('2026-12-02'), 1e-6);
        // Le 3 : le LQQ est acheté 10 € et valorisé 12 €
        self::assertEqualsWithDelta(10000 - 4000 - 200 + 5000 + 240, $this->equityAt('2026-12-03'), 1e-6);
        // Le 5 : l'apport compte, et le LVC garde sa clôture du 2
        self::assertEqualsWithDelta(12000 - 4000 - 200 + 5000 + 240, $this->equityAt('2026-12-05'), 1e-6);
        // Le 10 : nouvelle clôture du LVC
        self::assertEqualsWithDelta(12000 - 4000 - 200 + 6000 + 240, $this->equityAt('2026-12-10'), 1e-6);
    }

    public function testEquityAtDuJourDeLaValorisationDonneLaValeurDuPlan(): void
    {
        $this->execute($this->addLine(60), ExecutionSide::BUY, 60, 40, '2026-12-01');
        $this->entityManager->flush();
        $this->quote($this->plan, ['2026-12-02' => 50]);

        self::assertEqualsWithDelta($this->valuateAt(50, '2026-12-02')->equity, $this->equityAt('2026-12-02'), 1e-6);
    }

    public function testEquityAtRefuseDesPartsSansCotation(): void
    {
        $this->execute($this->addLine(10), ExecutionSide::BUY, 10, 100, '2026-12-01');
        $this->entityManager->flush();
        $this->quote($this->plan, ['2026-12-05' => 100]);

        // Le seul cours connu est postérieur à la date demandée
        $this->expectException(\DomainException::class);

        $this->equityAt('2026-12-02');
    }

    public function testRefuseDeValoriserUnAutrePlanSansCotation(): void
    {
        $other = $this->addPlan('LQQ.PA');
        $this->execute($this->addLine(10), ExecutionSide::BUY, 10, 100, '2026-12-01');
        $this->expectException(\DomainException::class);

        $this->valuate(20, $other);
    }

    public function testSignaleUnEcartEntreLesLignesEtLesOperations(): void
    {
        $this->execute($this->addLine(9), ExecutionSide::BUY, 10, 100, '2026-12-01');
        $this->expectException(\DomainException::class);

        $this->valuate(100);
    }

    public function testRefuseUnCoursNul(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->valuate(0);
    }

    private function valuate(float $price, ?TradingPlan $plan = null): PlanValuation
    {
        $this->entityManager->flush();

        return $this->planValuator->valuate($plan ?? $this->plan, $price, new \DateTimeImmutable('2026-12-04'));
    }

    private function valuateAt(float $price, string $date): PlanValuation
    {
        $this->entityManager->flush();

        return $this->planValuator->valuateAt($this->plan, $price, new \DateTimeImmutable($date));
    }

    private function equityAt(string $date): float
    {
        return $this->planValuator->equityAt($this->portfolio, new \DateTimeImmutable($date));
    }

    /**
     * @param array<string, int|float> $closes Clôture par date ; le véhicule doit déjà être enregistré
     */
    private function quote(TradingPlan $plan, array $closes): void
    {
        $vehicle = $plan->getVehicle();
        self::assertNotNull($vehicle);
        $this->quoteRepository->upsert($vehicle, array_map(
            static fn (string $date, int|float $close): QuoteData => new QuoteData(new \DateTimeImmutable($date), $close, $close, $close, $close),
            array_keys($closes),
            $closes,
        ));
    }

    private function addPlan(string $symbol): TradingPlan
    {
        $vehicle = (new Instrument())->setSymbol($symbol)->setName($symbol)->setType(InstrumentType::ETF);
        $plan = (new TradingPlan())->setVehicle($vehicle)->setPositionSize('750.00');
        $this->portfolio->addTradingPlan($plan);
        $this->entityManager->persist($vehicle);
        $this->entityManager->persist($plan);

        return $plan;
    }

    private function addCycle(TradingPlan $plan): Cycle
    {
        $cycle = (new Cycle())->setTradingPlan($plan)->setEntrypoint('7896')->setReferenceHigh('8400');
        $this->entityManager->persist($cycle);

        return $cycle;
    }

    private function addLine(int $quantity, bool $isCore = false, LineStatus $status = LineStatus::RUNNING, ?Cycle $cycle = null): Line
    {
        $line = (new Line())
            ->setCycle($cycle ?? $this->cycle)
            ->setRank(++$this->rank)
            ->setUnderlyingBuyLimit('7896')
            ->setQuantity($quantity)
            ->setIsCore($isCore)
            ->setStatus($status);
        $this->entityManager->persist($line);

        return $line;
    }

    private function execute(Line $line, ExecutionSide $side, int $quantity, float $price, string $date, string $fees = '0.00'): void
    {
        $execution = (new Execution())
            ->setLine($line)
            ->setSide($side)
            ->setQuantity($quantity)
            ->setPrice(number_format($price, 4, '.', ''))
            ->setTradeDate(new \DateTimeImmutable($date))
            ->setFees($fees);
        if (ExecutionSide::SELL === $side) {
            $execution->setPruBefore('0')->setRealizedPnl('0');
        }

        $this->entityManager->persist($execution);
    }

    private function move(CashMovementType $type, string $amount, string $date): void
    {
        $this->entityManager->persist(
            (new CashMovement())->setPortfolio($this->portfolio)->setType($type)->setAmount($amount)->setValueDate(new \DateTimeImmutable($date)),
        );
    }
}
