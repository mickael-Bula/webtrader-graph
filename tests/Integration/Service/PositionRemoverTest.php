<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\CycleOrigin;
use App\Enum\ExecutionSide;
use App\Enum\LogAction;
use App\Enum\LogOrigin;
use App\Service\ManualPosition;
use App\Service\ManualSale;
use App\Service\ManualTrade;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Service\PositionRemover;
use App\Tests\Integration\Engine\EngineTestCase;

/**
 * Portefeuille de 7 500 €.
 */
final class PositionRemoverTest extends EngineTestCase
{
    private PositionRemover $remover;
    private ManualTrade $manualTrade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->remover = self::getContainer()->get(PositionRemover::class);
        $this->manualTrade = self::getContainer()->get(ManualTrade::class);
    }

    public function testSupprimeLaPositionSonCycleEtRendLesEspeces(): void
    {
        $this->buy(100, 18.0, '2026-06-15', true);
        $line = $this->buy(40, 20.0);

        self::assertTrue($this->remover->canRemove($line));
        $this->remover->remove($line);

        self::assertSame([1, 1, 1], [$this->entityManager->getRepository(Cycle::class)->count(), $this->entityManager->getRepository(Line::class)->count(), $this->entityManager->getRepository(Execution::class)->count()]);
        $valuation = $this->valuate();
        self::assertSame(100, $valuation->quantity);
        self::assertEqualsWithDelta(18.0, $valuation->pru, 1e-9);
        self::assertEqualsWithDelta(5700.0, $valuation->cash, 1e-9);
    }

    public function testLeJournalGardeLAjoutEtLaSuppression(): void
    {
        $this->remover->remove($this->buy(40, 20.0));

        $this->entityManager->clear();
        [$added, $removed] = $this->logEntries();
        self::assertStringStartsWith('Position ajoutée à la main', (string) $added->getMessage());
        self::assertSame('Position supprimée : 40 LVC.PA achetées à 20,00 € le 01/10/2026', $removed->getMessage());
        self::assertSame([LogAction::POSITION_CLEANUP, LogOrigin::USER], [$removed->getAction(), $removed->getOrigin()]);
        foreach ([$added, $removed] as $entry) {
            self::assertSame([null, null, $this->plan->getId()], [$entry->getLine(), $entry->getCycle(), $entry->getTradingPlan()?->getId()]);
        }
    }

    public function testLeCycleGardeSesAutresLignesEtChangeDeDebut(): void
    {
        $first = $this->buy(40, 20.0, '2026-10-01');
        $cycle = $first->getCycle();
        self::assertNotNull($cycle);
        $second = $this->buy(42, 18.5, '2026-11-02', cycle: $cycle);

        $this->remover->remove($first);

        self::assertSame([$second], array_values($cycle->getLines()->toArray()));
        self::assertSame('2026-11-02', $cycle->getTriggeredOn()?->format('Y-m-d'));
        $entries = $this->logEntries();
        self::assertSame($cycle, (end($entries) ?: new LogEntry())->getCycle());

        // Le rang libéré peut être repris
        self::assertSame(1, $this->buy(40, 19.0, '2026-10-05', cycle: $cycle)->getRank());
    }

    /**
     * 100 parts à 18 €, dont 10 vendues, puis 90 à 20 € saisies par erreur : la seconde vente avait été enregistrée au PRU
     * de 19 €.
     */
    public function testRecalculeLesVentesDesAutresLignesFaitesApresLAchat(): void
    {
        $core = $this->buy(100, 18.0, '2026-06-15', true);
        $this->manualTrade->sellCore($this->plan, $this->sale(10, 21.0, '2026-07-01'));
        $mistake = $this->buy(90, 20.0);
        $this->manualTrade->sellCore($this->plan, $this->sale(10, 22.0, '2026-12-10'));
        self::assertSame([['18.0000', '30.00'], ['19.0000', '30.00']], $this->sales($core));

        $this->remover->remove($mistake);

        self::assertSame([['18.0000', '30.00'], ['18.0000', '40.00']], $this->sales($core));
        self::assertEqualsWithDelta(70.0, $this->valuate()->realizedPnl, 1e-9);
    }

    public function testRefuseUnePositionVendueEnPartie(): void
    {
        $line = $this->buy(40, 20.0);
        $this->manualTrade->sellLine($line, $this->sale(10, 21.5, '2026-12-10'));

        self::assertFalse($this->remover->canRemove($line));
        $this->expectExceptionObject(new \DomainException('Cette position a déjà été vendue, au moins en partie : elle ne peut plus être supprimée.'));

        $this->remover->remove($line);
    }

    public function testRefuseUnAchatDuMoteur(): void
    {
        $line = $this->buy(40, 20.0);
        $line->getCycle()?->setOrigin(CycleOrigin::WORKFLOW);

        self::assertFalse($this->remover->canRemove($line));
        $this->expectExceptionObject(new \DomainException('Seule une position saisie à la main peut être supprimée.'));

        $this->remover->remove($line);
    }

    /**
     * PRU et plus-value des ventes d'une ligne, par ordre d'enregistrement.
     *
     * @return list<array{?string, ?string}>
     */
    private function sales(Line $line): array
    {
        $sales = [];
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::SELL === $execution->getSide()) {
                $sales[] = [$execution->getPruBefore(), $execution->getRealizedPnl()];
            }
        }

        return $sales;
    }

    private function buy(int $quantity, float $price, string $date = '2026-10-01', bool $isCore = false, ?Cycle $cycle = null): Line
    {
        return $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable($date), $quantity, $price, 7800.0, $isCore, cycle: $cycle, fees: 0.0));
    }

    private function sale(int $quantity, float $price, string $date): ManualSale
    {
        return new ManualSale(new \DateTimeImmutable($date), $quantity, $price, 8100.0, fees: 0.0);
    }

    private function valuate(): PlanValuation
    {
        return self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 22.0, new \DateTimeImmutable('2026-12-11'));
    }
}
