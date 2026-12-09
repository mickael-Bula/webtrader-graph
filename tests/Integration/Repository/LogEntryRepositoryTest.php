<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Instrument;
use App\Entity\TradingPlan;
use App\Enum\InstrumentType;
use App\Enum\LogAction;
use App\Repository\LogEntryRepository;
use App\Service\TradeLogger;
use App\Tests\Integration\Engine\EngineTestCase;

final class LogEntryRepositoryTest extends EngineTestCase
{
    public function testRetourneLesDernieresSeancesDesPlusRecentesAuxPlusAnciennes(): void
    {
        $this->log('2026-12-01', 'Séance 1');
        $this->log('2026-12-02', 'Séance 2, entrée a');
        $this->log('2026-12-02', 'Séance 2, entrée b');
        $this->log('2026-12-03', 'Séance 3');

        self::assertSame(
            ['Séance 3', 'Séance 2, entrée b', 'Séance 2, entrée a', 'Séance 1'],
            $this->messages($this->repository()->findRecentSessions($this->plan)),
        );
    }

    public function testLaLimiteCompteLesSeancesEtNonLesEntrees(): void
    {
        $this->log('2026-12-01', 'Trop ancienne');
        $this->log('2026-12-02', 'Séance 2, entrée a');
        $this->log('2026-12-02', 'Séance 2, entrée b');
        $this->log('2026-12-02', 'Séance 2, entrée c');
        $this->log('2026-12-03', 'Séance 3');

        self::assertSame(
            ['Séance 3', 'Séance 2, entrée c', 'Séance 2, entrée b', 'Séance 2, entrée a'],
            $this->messages($this->repository()->findRecentSessions($this->plan, 2)),
        );
    }

    public function testIgnoreLesAutresPlans(): void
    {
        $portfolio = $this->plan->getPortfolio() ?? self::fail();
        $etf = (new Instrument())->setSymbol('CW8.PA')->setName('MSCI World')->setType(InstrumentType::ETF);
        $other = (new TradingPlan())->setVehicle($etf)->setPositionSize('500.00');
        $portfolio->addTradingPlan($other);
        $this->entityManager->persist($etf);
        $this->entityManager->persist($other);
        $this->log('2026-12-01', 'Ce plan');
        self::getContainer()->get(TradeLogger::class)->log(LogAction::SETUP, 'Autre plan', $other, marketDate: new \DateTimeImmutable('2026-12-02'));
        $this->entityManager->flush();

        self::assertSame(['Ce plan'], $this->messages($this->repository()->findRecentSessions($this->plan)));
    }

    public function testSansEntreeRetourneUneListeVide(): void
    {
        self::assertSame([], $this->repository()->findRecentSessions($this->plan));
    }

    private function log(string $date, string $message): void
    {
        self::getContainer()->get(TradeLogger::class)->log(LogAction::SETUP, $message, $this->plan, marketDate: new \DateTimeImmutable($date));
        $this->entityManager->flush();
    }

    private function repository(): LogEntryRepository
    {
        return self::getContainer()->get(LogEntryRepository::class);
    }

    /**
     * @param list<\App\Entity\LogEntry> $entries
     *
     * @return list<string|null>
     */
    private function messages(array $entries): array
    {
        return array_map(static fn ($entry): ?string => $entry->getMessage(), $entries);
    }
}
