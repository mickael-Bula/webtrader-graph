<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\InstrumentType;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Portefeuille de 7 500 €, lignes de 750 €. Séance clôturée à 8 000 pour le CAC et à 22 € pour le LVC.
 */
final class CycleOpenerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private CycleOpener $cycleOpener;
    private TradingPlan $plan;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cycleOpener = self::getContainer()->get(CycleOpener::class);

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        $this->plan = (new TradingPlan())->setVehicle($lvc)->setPositionSize('750.00');
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($this->plan);
        $user->addPortfolio($portfolio);

        foreach ([$user, $cac, $lvc, $portfolio, $this->plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    public function testOuvreUnCycleEnAttente(): void
    {
        $cycle = $this->open();

        self::assertSame(CycleStatus::WAITING, $cycle->getStatus());
        self::assertSame(CycleOrigin::WORKFLOW, $cycle->getOrigin());
        self::assertTrue($cycle->isActive());
        self::assertSame('8000.0000', $cycle->getReferenceHigh());
        self::assertSame('7520.0000', $cycle->getEntrypoint());

        $plan = $cycle->getTradingPlan();
        self::assertSame('8000.0000', $plan?->getUpperRange());
        self::assertSame('7520.0000', $plan->getBuyLimit());
    }

    /**
     * Limites : 22 € diminués de 2 x 6, 8 et 10 %.
     */
    public function testCreeLesLignesEnAttente(): void
    {
        $lines = $this->open()->getLines()->toArray();

        self::assertSame([1, 2, 3], $this->each($lines, static fn (Line $line) => $line->getRank()));
        self::assertSame(['7520.0000', '7360.0000', '7200.0000'], $this->each($lines, static fn (Line $line) => $line->getUnderlyingBuyLimit()));
        self::assertSame(['19.3600', '18.4800', '17.6000'], $this->each($lines, static fn (Line $line) => $line->getVehicleBuyLimit()));
        self::assertSame([39, 41, 43], $this->each($lines, static fn (Line $line) => $line->getInitialQuantity()));
        foreach ($lines as $line) {
            self::assertSame(LineStatus::WAITING, $line->getStatus());
            self::assertSame(0, $line->getQuantity());
            self::assertNull($line->getVehicleSellTarget());
        }
    }

    public function testSuitLesReglagesDuPlan(): void
    {
        $this->plan->setSpread(1)->setLinesPerCycle(2);

        $lines = $this->open()->getLines()->toArray();

        self::assertSame(['7760.0000', '7680.0000'], $this->each($lines, static fn (Line $line) => $line->getUnderlyingBuyLimit()));
    }

    /**
     * Le CAC vient de casser le seuil de 7 520, qui devient le plus haut, mais n'a pas encore clôturé en dessous de 8 000.
     */
    public function testLesLimitesPartentDeLaClotureEtNonDuPlusHaut(): void
    {
        $lines = $this->open(referenceHigh: 7520)->getLines()->toArray();

        // 7 520 - 6 % = 7 068,80, soit 11,64 % sous la clôture
        self::assertSame('7068.8000', $lines[0]->getUnderlyingBuyLimit());
        self::assertSame('16.8800', $lines[0]->getVehicleBuyLimit());
    }

    public function testJournaliseLesOrdresASaisir(): void
    {
        $lines = $this->open()->getLines()->toArray();

        $entries = $this->entityManager->getRepository(LogEntry::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(3, $entries);
        self::assertSame(LogAction::PENDING_ORDER_CREATE, $entries[0]->getAction());
        self::assertSame(LogContext::WAITING, $entries[0]->getContext());
        self::assertSame("Ordre d'achat à saisir : 39 LVC.PA à 19,36 €", $entries[0]->getMessage());
        self::assertSame('2026-12-04', $entries[0]->getMarketDate()?->format('Y-m-d'));
        self::assertSame('19.3600', $entries[0]->getPayload()['vehicleBuyLimit'] ?? null);
        self::assertSame($lines[0]->getId(), $entries[0]->getLine()?->getId());
    }

    /**
     * Le CORE vise 25 % d'un portefeuille qui reste à 7 500 €, les parts valant leur prix d'achat : 85 parts valent 1 870 €,
     * 86 parts valent 1 892 €.
     */
    #[TestWith([0, true, true], 'plan sans CORE')]
    #[TestWith([85, true, true], 'CORE à 24,9 %')]
    #[TestWith([86, true, false], 'CORE à 25,2 %')]
    #[TestWith([86, false, true], 'parts de trading')]
    public function testLesLignesSontCoreTantQuIlEstIncomplet(int $heldQuantity, bool $heldAsCore, bool $expected): void
    {
        if ($heldQuantity > 0) {
            $this->hold($heldQuantity, $heldAsCore);
        }

        $lines = $this->open()->getLines()->toArray();

        self::assertSame([$expected, $expected, $expected], $this->each($lines, static fn (Line $line) => $line->isCore()));
    }

    public function testRefuseUneLigneTropPetite(): void
    {
        $this->plan->setPositionSize('5.00');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('LVC.PA');

        $this->open();
    }

    public function testLaBaseRefuseDeuxCyclesActifs(): void
    {
        $this->cycleOpener->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();
        $this->expectException(UniqueConstraintViolationException::class);

        $this->cycleOpener->open($this->plan, 7520, $this->marketDay());
        $this->entityManager->flush();
    }

    /**
     * Ouvre un cycle, l'enregistre et le relit en base.
     */
    private function open(float $referenceHigh = 8000): Cycle
    {
        $cycle = $this->cycleOpener->open($this->plan, $referenceHigh, $this->marketDay());
        $this->entityManager->flush();
        $id = $cycle->getId();
        $this->entityManager->clear();

        $saved = $this->entityManager->find(Cycle::class, $id);
        self::assertNotNull($saved);

        return $saved;
    }

    private function marketDay(): MarketDay
    {
        $date = new \DateTimeImmutable('2026-12-04');

        return new MarketDay($date, new QuoteData($date, 7950, 8010, 7940, 8000), new QuoteData($date, 21.8, 22.1, 21.7, 22));
    }

    private function hold(int $quantity, bool $isCore): void
    {
        $line = (new Line())->setRank(1)->setUnderlyingBuyLimit('7900')->setStatus(LineStatus::RUNNING)->setIsCore($isCore)->setInitialQuantity($quantity)->setQuantity($quantity);
        $cycle = (new Cycle())->setEntrypoint('7900')->setReferenceHigh('8400')->setStatus(CycleStatus::RUNNING)->setIsActive(false)->addLine($line);
        $this->plan->addCycle($cycle);
        $execution = (new Execution())->setLine($line)->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice('22')->setTradeDate(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager->persist($execution);
        $this->entityManager->flush();
    }

    /**
     * @param array<Line> $lines
     *
     * @return list<mixed>
     */
    private function each(array $lines, callable $getter): array
    {
        return array_values(array_map($getter, $lines));
    }
}
