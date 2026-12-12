<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Broker\BrokerageFeeCalculator;
use App\Broker\BrokerOrderStateResolver;
use App\Engine\CycleOpener;
use App\Entity\CashMovement;
use App\Entity\Cycle;
use App\Entity\LogEntry;
use App\Entity\Portfolio;
use App\Enum\CashMovementType;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LineRepository;
use App\Service\CashMovementRecorder;
use App\Service\PlanValuator;
use App\Service\TradeLogger;
use App\Tests\Integration\Engine\EngineTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

/**
 * Aujourd'hui : 11/12/2026. Ordres du cycle de test : R1 (39 à 19,36 €), R2 (41 à 18,48 €) et R3 (43 à 17,60 €),
 * soit 2 269,52 € bloqués.
 */
final class CashMovementRecorderTest extends EngineTestCase
{
    private CashMovementRecorder $recorder;
    private Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $clock = new MockClock('2026-12-11 10:00:00');
        $this->recorder = new CashMovementRecorder(
            $container->get(PlanValuator::class),
            $container->get(LineRepository::class),
            $container->get(BrokerOrderStateResolver::class),
            $container->get(TradeLogger::class),
            $this->entityManager,
            $clock,
            $container->get(BrokerageFeeCalculator::class),
        );
        $portfolio = $this->plan->getPortfolio();
        self::assertNotNull($portfolio);
        $this->portfolio = $portfolio;
    }

    public function testEnregistreUnApportEtLeJournalise(): void
    {
        $movement = $this->recorder->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'), '  prime  ');

        self::assertNotNull($movement->getId());
        self::assertSame([CashMovementType::DEPOSIT, '1000.00', '2026-12-10', 'prime'], [$movement->getType(), $movement->getAmount(), $movement->getValueDate()?->format('Y-m-d'), $movement->getComment()]);
        self::assertSame(8500.0, $this->cash());

        $entries = $this->logEntries();
        self::assertCount(1, $entries);
        self::assertSame(LogAction::CASH_MOVEMENT, $entries[0]->getAction());
        self::assertSame(LogOrigin::USER, $entries[0]->getOrigin());
        self::assertSame($this->plan, $entries[0]->getTradingPlan());
        self::assertSame('2026-12-10', $entries[0]->getMarketDate()?->format('Y-m-d'));
        self::assertSame('Apport de 1 000,00 € le 10/12/2026 (prime)', $entries[0]->getMessage());
    }

    public function testEnregistreUnRetraitSansCommentaire(): void
    {
        $movement = $this->recorder->withdraw($this->portfolio, 2000, new \DateTimeImmutable('2026-12-11'), ' ');

        self::assertSame([CashMovementType::WITHDRAWAL, null], [$movement->getType(), $movement->getComment()]);
        self::assertSame(5500.0, $this->cash());
        self::assertSame('Retrait de 2 000,00 € le 11/12/2026', $this->logEntries()[0]->getMessage());
    }

    public function testUnRetraitNePeutPasDepasserLeDisponible(): void
    {
        $this->waitingCycle();

        try {
            $this->recorder->withdraw($this->portfolio, 5224.79, new \DateTimeImmutable('2026-12-11'));
            self::fail('Le retrait devait être refusé.');
        } catch (\DomainException $exception) {
            self::assertSame('Retrait impossible : 5 224,78 € disponibles, une fois retirés les 2 275,22 € bloqués par les ordres en attente.', $exception->getMessage());
        }
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());

        // Tout le disponible peut être retiré
        $this->recorder->withdraw($this->portfolio, 5224.78, new \DateTimeImmutable('2026-12-11'));
        self::assertEqualsWithDelta(0.0, $this->recorder->availableCash($this->portfolio), 0.001);
    }

    /**
     * R2, saisi chez le courtier puis retiré de la stratégie, reste bloqué tant que son annulation n'y est pas confirmée.
     */
    public function testUnOrdreAAnnulerResteBloque(): void
    {
        $r2 = $this->waitingCycle()->getLines()->filter(static fn ($line): bool => 2 === $line->getRank())->first();
        self::assertNotFalse($r2);
        $r2->markPlaced(new \DateTimeImmutable('2027-03-10'))->setStatus(LineStatus::CANCELLED);
        $this->entityManager->flush();

        // Trois ordres, avec 1,90 € de frais chacun
        self::assertEqualsWithDelta(7500 - 2269.52 - 3 * 1.90, $this->recorder->availableCash($this->portfolio), 0.001);
    }

    /**
     * @return iterable<string, array{float, string, string}>
     */
    public static function invalidMovements(): iterable
    {
        yield 'montant nul' => [0.0, '2026-12-10', 'Le montant doit être supérieur à zéro.'];
        yield 'montant négatif' => [-10.0, '2026-12-10', 'Le montant doit être supérieur à zéro.'];
        yield 'date future' => [100.0, '2026-12-12', 'La date ne peut pas être dans le futur.'];
    }

    #[DataProvider('invalidMovements')]
    public function testRefuseUnMouvementIncoherent(float $amount, string $date, string $message): void
    {
        foreach (['deposit', 'withdraw'] as $method) {
            try {
                $this->recorder->{$method}($this->portfolio, $amount, new \DateTimeImmutable($date));
                self::fail(sprintf('%s devait être refusé.', $method));
            } catch (\DomainException $exception) {
                self::assertSame($message, $exception->getMessage(), $method);
            }
        }
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());
    }

    public function testSupprimeUnMouvementSaisiParErreur(): void
    {
        $deposit = $this->recorder->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));
        $withdrawal = $this->recorder->withdraw($this->portfolio, 300, new \DateTimeImmutable('2026-12-10'));

        $this->recorder->delete($withdrawal);
        $this->recorder->delete($deposit);

        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count());
        self::assertSame(7500.0, $this->cash());
        $deletions = array_values(array_filter($this->logEntries(), static fn (LogEntry $entry): bool => str_starts_with((string) $entry->getMessage(), 'Suppression')));
        self::assertSame(['Suppression : Retrait de 300,00 € le 10/12/2026', 'Suppression : Apport de 1 000,00 € le 10/12/2026'], array_map(static fn (LogEntry $entry): ?string => $entry->getMessage(), $deletions));
        self::assertSame('2026-12-11', $deletions[0]->getMarketDate()?->format('Y-m-d'));
    }

    /**
     * Supprimer un apport revient à retirer son montant : refusé s'il dépasse le disponible.
     */
    public function testRefuseDeSupprimerUnApportDejaDepense(): void
    {
        $deposit = $this->recorder->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));
        $this->recorder->withdraw($this->portfolio, 8000, new \DateTimeImmutable('2026-12-11'));

        $this->expectExceptionObject(new \DomainException('Suppression impossible : 500,00 € disponibles, une fois retirés les 0,00 € bloqués par les ordres en attente.'));

        $this->recorder->delete($deposit);
    }

    public function testAbaisseLeCapitalPourRecalerLesEspecesSurLeCourtier(): void
    {
        $capital = $this->recorder->alignCashWithBroker($this->portfolio, 5800);

        self::assertSame(5800.0, $capital);
        self::assertSame('5800.00', $this->portfolio->getInitialCapital());
        self::assertSame(5800.0, $this->cash());
        self::assertSame(0, $this->entityManager->getRepository(CashMovement::class)->count(), 'La correction ne crée ni apport ni retrait.');

        $entry = $this->logEntries()[0];
        self::assertSame(LogAction::SETUP, $entry->getAction());
        self::assertSame(LogContext::PARAM, $entry->getContext());
        self::assertSame(LogOrigin::USER, $entry->getOrigin());
        self::assertSame('2026-12-11', $entry->getMarketDate()?->format('Y-m-d'));
        self::assertSame('Capital initial corrigé : 7 500,00 € → 5 800,00 € (espèces recalées sur 5 800,00 € chez le courtier)', $entry->getMessage());
    }

    /**
     * Les apports restent comptés : seul l'écart avec le courtier passe dans le capital.
     */
    public function testGardeLesMouvementsEtNeCorrigeQueLEcart(): void
    {
        $this->recorder->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));

        self::assertSame(7000.0, $this->recorder->alignCashWithBroker($this->portfolio, 8000));
        self::assertSame(8000.0, $this->cash());
    }

    public function testPeutAussiRelever(): void
    {
        self::assertSame(9000.0, $this->recorder->alignCashWithBroker($this->portfolio, 9000));
    }

    public function testUneBaisseNePeutPasDepasserLeDisponible(): void
    {
        $this->waitingCycle();

        try {
            $this->recorder->alignCashWithBroker($this->portfolio, 2000);
            self::fail('La correction devait être refusée.');
        } catch (\DomainException $exception) {
            self::assertSame('Correction impossible : 5 224,78 € disponibles, une fois retirés les 2 275,22 € bloqués par les ordres en attente.', $exception->getMessage());
        }
        self::assertSame('7500.00', $this->portfolio->getInitialCapital());
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function invalidBrokerCash(): iterable
    {
        yield 'déjà égal' => [7500.0, "Les espèces de l'application sont déjà de 7 500,00 € : rien à corriger."];
        yield 'négatif' => [-1.0, 'Le solde espèces ne peut pas être négatif.'];
    }

    #[DataProvider('invalidBrokerCash')]
    public function testRefuseUneCorrectionIncoherente(float $brokerCash, string $message): void
    {
        try {
            $this->recorder->alignCashWithBroker($this->portfolio, $brokerCash);
            self::fail('La correction devait être refusée.');
        } catch (\DomainException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame('7500.00', $this->portfolio->getInitialCapital());
        self::assertSame([], $this->logEntries());
    }

    /**
     * Apport de 1 000 € : espèces de 8 500 €. Les recaler sur 500 € ferait passer le capital à -500 €.
     */
    public function testLeCapitalDoitResterPositif(): void
    {
        $this->recorder->deposit($this->portfolio, 1000, new \DateTimeImmutable('2026-12-10'));

        $this->expectExceptionObject(new \DomainException('Le capital initial deviendrait de -500,00 € : il doit rester supérieur à zéro.'));

        $this->recorder->alignCashWithBroker($this->portfolio, 500);
    }

    private function cash(): float
    {
        return self::getContainer()->get(PlanValuator::class)->cash($this->portfolio, new \DateTimeImmutable('2026-12-11'));
    }

    private function waitingCycle(): Cycle
    {
        $cycle = self::getContainer()->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        $this->entityManager->flush();

        return $cycle;
    }
}
