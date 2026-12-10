<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CycleStatus;
use App\Enum\InstrumentType;
use App\Enum\LogAction;
use App\MarketData\QuoteData;
use App\Repository\PortfolioRepository;
use App\Repository\QuoteRepository;
use App\Service\PortfolioSettings;
use App\Service\PortfolioSetup;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Dernière séance, le 4 décembre 2026 : CAC à 8 400 au plus haut et 8 350 en clôture, LVC à 45,80 € en clôture.
 */
final class PortfolioSetupTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private QuoteRepository $quoteRepository;
    private PortfolioRepository $portfolioRepository;
    private PortfolioSetup $portfolioSetup;
    private User $user;
    private Instrument $lvc;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $this->portfolioRepository = self::getContainer()->get(PortfolioRepository::class);
        $this->portfolioSetup = self::getContainer()->get(PortfolioSetup::class);

        $this->user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $this->lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($cac);
        foreach ([$this->user, $cac, $this->lvc] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $date = new \DateTimeImmutable('2026-12-04');
        $this->quoteRepository->upsert($cac, [new QuoteData($date, 8380, 8400, 8340, 8350)]);
        $this->quoteRepository->upsert($this->lvc, [new QuoteData($date, 46, 46.3, 45.7, 45.8)]);
    }

    public function testCreeLePortefeuilleEtLePlan(): void
    {
        $settings = $this->settings(capital: 7500, positionSize: 750, spread: 2, referenceHigh: 8500);
        $settings->accountType = AccountType::CTO;

        $this->portfolioSetup->create($this->user, $this->lvc, $settings);

        $this->entityManager->clear();
        $portfolios = $this->portfolioRepository->findAll();
        self::assertCount(1, $portfolios);
        $portfolio = $portfolios[0];
        self::assertSame('trader@example.com', $portfolio->getOwner()?->getEmail());
        self::assertSame('7500.00', $portfolio->getInitialCapital());
        self::assertSame(AccountType::CTO, $portfolio->getAccountType());

        self::assertCount(1, $portfolio->getTradingPlans());
        $plan = $portfolio->getTradingPlans()->first();
        self::assertNotFalse($plan);
        self::assertSame('LVC.PA', $plan->getVehicle()?->getSymbol());
        self::assertSame('100.00', $plan->getAllocationPercent());
        self::assertSame('750.00', $plan->getPositionSize());
        self::assertSame(2, $plan->getSpread());
        self::assertSame([25, 50, 75], $plan->getPhaseThresholds());
        self::assertSame('8500.0000', $plan->getUpperRange());
        self::assertSame('7990.0000', $plan->getBuyLimit());
        self::assertSame('2026-12-04', $plan->getLastProcessedDate()?->format('Y-m-d'));
        self::assertTrue($plan->isEnabled());
    }

    public function testLePlusHautParDefautEstCeluiDeLaDerniereSeance(): void
    {
        $portfolio = $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());

        $plan = $portfolio->getTradingPlans()->first();
        self::assertNotFalse($plan);
        self::assertSame('8400.0000', $plan->getUpperRange());
        self::assertSame('7896.0000', $plan->getBuyLimit());
    }

    public function testLesEntitesCreeesSontValides(): void
    {
        $portfolio = $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());

        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertCount(0, $validator->validate($portfolio));
        self::assertCount(0, $validator->validate($portfolio->getTradingPlans()->first()));
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith([45.79, null, 2, ['positionSize']], 'ligne inférieure au prix d\'une part')]
    #[TestWith([45.8, null, 2, []], 'ligne égale au prix d\'une part')]
    #[TestWith([750.0, 8900.0, 2, ['referenceHigh']], 'seuil à 8 366, au-dessus du cours')]
    #[TestWith([750.0, 8880.0, 2, []], 'seuil à 8 347,20, sous le cours')]
    #[TestWith([750.0, 8880.0, 1, ['referenceHigh']], 'même plus haut, avec un palier de 1 %')]
    #[TestWith([40.0, 8900.0, 2, ['positionSize', 'referenceHigh']], 'deux erreurs')]
    public function testCompareLesReglagesAuxDerniersCours(float $positionSize, ?float $referenceHigh, int $spread, array $expected): void
    {
        $errors = $this->portfolioSetup->check($this->settings(positionSize: $positionSize, referenceHigh: $referenceHigh, spread: $spread), $this->lvc);

        self::assertSame($expected, array_keys($errors));
    }

    public function testRefuseDeCreerAvecUnReglageInvalide(): void
    {
        try {
            $this->portfolioSetup->create($this->user, $this->lvc, $this->settings(positionSize: 40));
            self::fail('Le réglage aurait dû être refusé.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('45,80 €', $e->getMessage());
        }

        self::assertSame(0, $this->portfolioRepository->count());
    }

    public function testRefuseDesReglagesIncomplets(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->portfolioSetup->create($this->user, $this->lvc, new PortfolioSettings());
    }

    public function testRefuseUnDeuxiemePortefeuille(): void
    {
        $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());

        $this->expectException(\DomainException::class);

        $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());
    }

    public function testOuvreLePremierCycle(): void
    {
        $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());

        $cycle = $this->savedCycle();
        self::assertSame(CycleStatus::WAITING, $cycle->getStatus());
        self::assertSame('8400.0000', $cycle->getReferenceHigh());
        self::assertSame('7896.0000', $cycle->getEntrypoint());
        self::assertCount(3, $cycle->getLines());
        self::assertSame([LogAction::SETUP, ...array_fill(0, 3, LogAction::PENDING_ORDER_CREATE)], $this->loggedActions());
    }

    public function testUneModificationRemplaceLesOrdresEnAttente(): void
    {
        $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());
        $formerCycle = $this->savedCycle();
        $plan = $formerCycle->getTradingPlan();
        self::assertNotNull($plan);

        $formerId = $formerCycle->getId();
        $this->portfolioSetup->update($plan, $this->settings(positionSize: 1500, spread: 1));

        $cycle = $this->savedCycle();
        self::assertNotSame($formerId, $cycle->getId());
        self::assertSame('8148.0000', $cycle->getEntrypoint());
        self::assertSame('8148.0000', $cycle->getTradingPlan()?->getBuyLimit());
        self::assertSame(3, $this->entityManager->getRepository(Line::class)->count());
        self::assertContains(LogAction::POSITION_CLEANUP, $this->loggedActions());
    }

    public function testUneModificationSignaleLesOrdresSaisisAAnnulerChezLeCourtier(): void
    {
        $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());
        $cycle = $this->savedCycle();
        $plan = $cycle->getTradingPlan();
        self::assertNotNull($plan);
        foreach ($cycle->getLines() as $line) {
            if (1 === $line->getRank()) {
                $line->markPlaced(new \DateTimeImmutable('2099-12-31'));
                $placed = sprintf('R1 : %d à %s €', $line->getPlacedQuantity(), number_format((float) $line->getPlacedVehicleLimit(), 2, ',', ' '));
            }
        }
        $this->entityManager->flush();
        self::assertTrue(isset($placed));

        $this->portfolioSetup->update($plan, $this->settings(positionSize: 1500, spread: 1));

        $cleanup = $this->entityManager->getRepository(LogEntry::class)->findOneBy(['action' => LogAction::POSITION_CLEANUP]);
        self::assertSame('Ordres en attente supprimés par la nouvelle configuration ; à annuler chez le courtier : '.$placed, $cleanup?->getMessage());
    }

    public function testUneModificationOuvreLeCycleDUnPlanQuiNEnAPas(): void
    {
        $this->portfolioSetup->create($this->user, $this->lvc, $this->settings());
        $cycle = $this->savedCycle();
        $plan = $cycle->getTradingPlan();
        self::assertNotNull($plan);
        foreach ($cycle->getLines() as $line) {
            $this->entityManager->remove($line);
        }
        $plan->removeCycle($cycle);
        $this->entityManager->remove($cycle);
        $this->entityManager->flush();

        $this->portfolioSetup->update($plan, $this->settings());

        self::assertCount(3, $this->savedCycle()->getLines());
    }

    public function testRefuseDeModifierUnPlanQuiADejaAchete(): void
    {
        $plan = $this->portfolioSetup->create($this->user, $this->lvc, $this->settings())->getTradingPlans()->first();
        self::assertNotFalse($plan);
        $plan->addCycle((new Cycle())->setStatus(CycleStatus::CLOSED));

        $this->expectException(\DomainException::class);

        $this->portfolioSetup->update($plan, $this->settings(capital: 9000));
    }

    public function testRefuseUnVehiculeSansCotation(): void
    {
        $lqq = (new Instrument())->setSymbol('LQQ.PA')->setName('LQQ')->setType(InstrumentType::ETF)->setUnderlying($this->lvc->getUnderlying());
        $this->entityManager->persist($lqq);
        $this->entityManager->flush();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('LQQ.PA');

        $this->portfolioSetup->check($this->settings(), $lqq);
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith([7500.0, 750.0, 2, []], 'réglages corrects')]
    #[TestWith([null, 750.0, 2, ['capital']], 'capital absent')]
    #[TestWith([-1.0, null, 2, ['capital', 'positionSize']], 'capital négatif et ligne absente')]
    #[TestWith([500.0, 750.0, 2, ['positionSize']], 'ligne supérieure au capital')]
    #[TestWith([7500.0, 750.0, 4, ['spread']], 'palier inconnu')]
    public function testValideLaSaisie(?float $capital, ?float $positionSize, int $spread, array $expected): void
    {
        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($this->settings($capital, $positionSize, $spread));

        $properties = [];
        foreach ($violations as $violation) {
            $properties[] = $violation->getPropertyPath();
        }
        self::assertSame($expected, array_values(array_unique($properties)));
    }

    /**
     * Relit en base l'unique cycle.
     */
    private function savedCycle(): Cycle
    {
        $this->entityManager->clear();
        $cycles = $this->entityManager->getRepository(Cycle::class)->findAll();
        self::assertCount(1, $cycles);

        return $cycles[0];
    }

    /**
     * @return list<LogAction|null>
     */
    private function loggedActions(): array
    {
        $entries = $this->entityManager->getRepository(LogEntry::class)->findBy([], ['id' => 'ASC']);

        return array_map(static fn (LogEntry $entry): ?LogAction => $entry->getAction(), $entries);
    }

    private function settings(?float $capital = 7500, ?float $positionSize = 750, int $spread = 2, ?float $referenceHigh = null): PortfolioSettings
    {
        $settings = new PortfolioSettings();
        $settings->capital = $capital;
        $settings->positionSize = $positionSize;
        $settings->spread = $spread;
        $settings->referenceHigh = $referenceHigh;

        return $settings;
    }
}
