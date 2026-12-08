<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\InstrumentType;
use App\MarketData\MarketDay;
use App\MarketData\QuoteData;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Portefeuille de 7 500 €, avec un plan sur le LVC (levier 2) et des lignes de 750 €.
 */
abstract class EngineTestCase extends KernelTestCase
{
    protected EntityManagerInterface $entityManager;
    protected TradingPlan $plan;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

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

    /**
     * Les cours non précisés sont égaux à la clôture.
     */
    protected function marketDay(float $underlyingClose = 8000, float $vehicleClose = 22, ?float $underlyingHigh = null, string $date = '2026-12-04', ?float $vehicleOpen = null, ?float $vehicleHigh = null, ?float $vehicleLow = null): MarketDay
    {
        $date = new \DateTimeImmutable($date);
        $underlyingHigh ??= $underlyingClose;

        return new MarketDay(
            $date,
            new QuoteData($date, $underlyingClose, $underlyingHigh, $underlyingClose, $underlyingClose),
            new QuoteData($date, $vehicleOpen ?? $vehicleClose, $vehicleHigh ?? $vehicleClose, $vehicleLow ?? $vehicleClose, $vehicleClose),
        );
    }

    /**
     * @return list<LogEntry>
     */
    protected function logEntries(): array
    {
        return $this->entityManager->getRepository(LogEntry::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @param iterable<Line>        $lines
     * @param callable(Line): mixed $getter
     *
     * @return list<mixed>
     */
    protected function each(iterable $lines, callable $getter): array
    {
        $values = [];
        foreach ($lines as $line) {
            $values[] = $getter($line);
        }

        return $values;
    }
}
