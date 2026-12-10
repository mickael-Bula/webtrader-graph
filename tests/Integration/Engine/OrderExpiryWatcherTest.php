<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Engine\CycleOpener;
use App\Engine\OrderExpiryWatcher;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Ordre R1 de 39 parts à 19,36 €, saisi et valable jusqu'au 10 mars 2027 : à renouveler à partir du 10 février.
 */
final class OrderExpiryWatcherTest extends EngineTestCase
{
    private Line $order;

    protected function setUp(): void
    {
        parent::setUp();

        $cycle = self::getContainer()->get(CycleOpener::class)->open($this->plan, 8000, $this->marketDay());
        foreach ($cycle->getLines() as $line) {
            if (1 === $line->getRank()) {
                $this->order = $line->markPlaced(new \DateTimeImmutable('2027-03-10'));
            }
        }
        $this->entityManager->flush();
    }

    public function testSignaleLeRenouvellementALaSeanceQuiFranchitLeDelai(): void
    {
        $this->watch(previous: '2027-02-08', current: '2027-02-10');

        self::assertSame(["Ordre d'achat à renouveler avant le 10/03/2027 : 39 LVC.PA à 19,36 €"], $this->messages());
        self::assertSame($this->order, $this->expiryEntries()[0]->getLine());
    }

    public function testSignaleLExpirationALaSeanceQuiSuitLeDernierJourDeValidite(): void
    {
        $this->watch(previous: '2027-03-10', current: '2027-03-11');

        self::assertSame(["Ordre d'achat expiré chez le courtier le 10/03/2027, à saisir de nouveau : 39 LVC.PA à 19,36 €"], $this->messages());
    }

    public function testUnOrdreAAnnulerQuiExpireNAPlusRienAAnnuler(): void
    {
        $this->order->setStatus(LineStatus::CANCELLED);

        $this->watch(previous: '2027-03-10', current: '2027-03-11');

        self::assertSame(["Ordre d'achat expiré chez le courtier le 10/03/2027, plus rien à annuler : 39 LVC.PA à 19,36 €"], $this->messages());
    }

    public function testUnOrdreAAnnulerNEstPasARenouveler(): void
    {
        $this->order->setStatus(LineStatus::CANCELLED);

        $this->watch(previous: '2027-02-08', current: '2027-02-10');

        self::assertSame([], $this->messages());
    }

    /**
     * Chaque événement n'est signalé qu'une fois : les séances suivantes ne le répètent pas.
     */
    #[TestWith(['2027-01-04', '2027-01-05'], 'loin de la fin de validité')]
    #[TestWith(['2027-02-10', '2027-02-11'], 'déjà à renouveler')]
    #[TestWith(['2027-03-11', '2027-03-12'], 'déjà expiré')]
    public function testNeSignaleRienEnDehorsDesSeancesQuiFranchissentUneDate(string $previous, string $current): void
    {
        $this->watch($previous, $current);

        self::assertSame([], $this->messages());
    }

    public function testIgnoreLesOrdresJamaisSaisis(): void
    {
        $this->order->clearPlacement();

        $this->watch(previous: '2027-03-10', current: '2027-03-11');

        self::assertSame([], $this->messages());
    }

    private function watch(string $previous, string $current): void
    {
        $this->entityManager->flush();
        self::getContainer()->get(OrderExpiryWatcher::class)->watch($this->plan, $this->marketDay(date: $current), new \DateTimeImmutable($previous));
        $this->entityManager->flush();
    }

    /**
     * @return list<LogEntry>
     */
    private function expiryEntries(): array
    {
        return array_values(array_filter($this->logEntries(), static fn (LogEntry $entry): bool => LogAction::TRAILING_ADJUSTMENT === $entry->getAction()));
    }

    /**
     * @return list<string|null>
     */
    private function messages(): array
    {
        return array_map(static fn (LogEntry $entry): ?string => $entry->getMessage(), $this->expiryEntries());
    }
}
