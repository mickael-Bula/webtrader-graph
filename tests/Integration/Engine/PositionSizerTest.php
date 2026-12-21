<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\PositionSizer;
use App\Entity\CashMovement;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Line;
use App\Enum\CashMovementType;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\PositionSizing;

/**
 * Portefeuille de 7 500 €, lignes fixes de 750 € ; séance du 04/12/2026, LVC clôturé à 22 € sauf mention contraire.
 */
final class PositionSizerTest extends EngineTestCase
{
    private PositionSizer $positionSizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->positionSizer = self::getContainer()->get(PositionSizer::class);
    }

    public function testRendLeMontantFixe(): void
    {
        self::assertSame(750.0, $this->positionSizer->amount($this->plan, $this->marketDay()));
    }

    public function testLeModeFixeExigeUnMontant(): void
    {
        $this->plan->setPositionSize(null);

        $this->expectException(\LogicException::class);
        $this->positionSizer->amount($this->plan, $this->marketDay());
    }

    /**
     * 5 % de 7 500 €. Le montant fixe est ignoré.
     */
    public function testRendUnPourcentageDuPortefeuille(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT);

        self::assertSame(375.0, $this->positionSizer->amount($this->plan, $this->marketDay()));
    }

    /**
     * 100 parts achetées à 22 € et valant 30 € : 5 300 € d'espèces et 3 000 € de parts, soit 8 300 €, dont 5 %.
     */
    public function testLesPartsDetenuesComptentAuDernierCours(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT);
        $this->hold(100);

        self::assertSame(415.0, $this->positionSizer->amount($this->plan, $this->marketDay(vehicleClose: 30)));
    }

    /**
     * Seul l'apport antérieur à la séance compte : 10 000 €, dont 5 %.
     */
    public function testUnApportAugmenteLaLigne(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT);
        $this->deposit('2500.00', '2026-12-03');
        $this->deposit('1000.00', '2026-12-05');

        self::assertSame(500.0, $this->positionSizer->amount($this->plan, $this->marketDay()));
    }

    /**
     * 7,5 % de la moitié du portefeuille allouée au plan, arrondis au centime : 7 777,77 € × 50 % × 7,5 % = 291,666 €, soit 291,67 €.
     */
    public function testSeRapporteALaPartAlloueeAuPlan(): void
    {
        $this->plan->setPositionSizing(PositionSizing::PERCENT)->setPositionSizePercent('7.50')->setAllocationPercent('50.00');
        $this->plan->getPortfolio()?->setInitialCapital('7777.77');
        $this->entityManager->flush();

        self::assertSame(291.67, $this->positionSizer->amount($this->plan, $this->marketDay()));
    }

    /**
     * Le plan, en montant fixe de 750 €, n'est pas modifié : 10 % de 7 500 €, ou 600 € fixes.
     */
    public function testCalculeUneAutreTailleSansModifierLePlan(): void
    {
        self::assertSame(750.0, $this->positionSizer->amountFor($this->plan, $this->marketDay(), PositionSizing::PERCENT, 10));
        self::assertSame(600.0, $this->positionSizer->amountFor($this->plan, $this->marketDay(), PositionSizing::FIXED, 600));
        self::assertSame(PositionSizing::FIXED, $this->plan->getPositionSizing());
        self::assertSame('750.00', $this->plan->getPositionSize());
    }

    private function hold(int $quantity): void
    {
        $line = (new Line())->setRank(1)->setUnderlyingBuyLimit('7900')->setStatus(LineStatus::RUNNING)->setInitialQuantity($quantity)->setQuantity($quantity);
        $cycle = (new Cycle())->setEntrypoint('7900')->setReferenceHigh('8400')->setStatus(CycleStatus::RUNNING)->setIsActive(false)->addLine($line);
        $this->plan->addCycle($cycle);
        $execution = (new Execution())->setLine($line)->setSide(ExecutionSide::BUY)->setQuantity($quantity)->setPrice('22')->setTradeDate(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager->persist($execution);
        $this->entityManager->flush();
    }

    private function deposit(string $amount, string $date): void
    {
        $portfolio = $this->plan->getPortfolio();
        self::assertNotNull($portfolio);
        $this->entityManager->persist(
            (new CashMovement())->setPortfolio($portfolio)->setType(CashMovementType::DEPOSIT)->setAmount($amount)->setValueDate(new \DateTimeImmutable($date)),
        );
        $this->entityManager->flush();
    }
}
