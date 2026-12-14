<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Performance;

use App\Entity\CashMovement;
use App\Entity\Instrument;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CashMovementType;
use App\Enum\InstrumentType;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Service\ManualPosition;
use App\Service\ManualTrade;
use App\Service\Performance\Performance;
use App\Service\Performance\PerformanceData;
use App\Service\Performance\PeriodPerformance;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Comparaison du portefeuille et du CAC : portefeuille de 10 000 €, dernière séance cotée le 04/12/2026.
 */
final class PerformanceDataTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private QuoteRepository $quoteRepository;
    private Instrument $cac;
    private Instrument $lvc;
    private Portfolio $portfolio;
    private TradingPlan $plan;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->quoteRepository = $container->get(QuoteRepository::class);

        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $this->cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC')->setType(InstrumentType::INDEX);
        $this->lvc = (new Instrument())->setSymbol('LVC.PA')->setName('LVC')->setType(InstrumentType::ETF)->setLeverage('2.00')->setUnderlying($this->cac);
        $this->plan = (new TradingPlan())->setVehicle($this->lvc)->setPositionSize('750.00')->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $this->portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('10000.00')->setAccountType(AccountType::PEA)->addTradingPlan($this->plan);
        $user->addPortfolio($this->portfolio);
        foreach ([$user, $this->cac, $this->lvc, $this->portfolio, $this->plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    /**
     * Créé avant le 31/12 : la comparaison part du 31/12/2025. 100 parts achetées 40 € le 01/12/2025 valent 42 € au départ
     * et 50 € à la fin ; un apport de 2 000 € est fait le 01/07/2026.
     */
    public function testPartDuDernier31DecembreQuandLePortefeuilleExisteDeja(): void
    {
        $this->createdOn('2025-06-01');
        $this->quote($this->cac, ['2025-12-31' => 7000, '2026-12-04' => 7700]);
        $this->quote($this->lvc, ['2025-12-31' => 42, '2026-12-04' => 50]);
        $this->buy('2025-12-01', 100, 40);
        $this->move(CashMovementType::DEPOSIT, '2000.00', '2026-07-01');

        $result = $this->periodPerformance();

        self::assertSame(['2025-12-31', '2026-12-04'], [$result->startDate->format('Y-m-d'), $result->endDate->format('Y-m-d')]);
        self::assertEqualsWithDelta(10000 - 4000 + 4200, $result->startEquity, 1e-6);
        self::assertEqualsWithDelta(10000 - 4000 + 2000 + 5000, $result->endEquity, 1e-6);
        self::assertEqualsWithDelta(2000.0, $result->netFlows, 1e-6);
        self::assertEqualsWithDelta(800.0, $result->gain, 1e-6);
        // 338 jours au total, dont 156 après l'apport
        self::assertEqualsWithDelta(800 / (10200 + 2000 * 156 / 338) * 100, $result->portfolioPercent, 1e-6);
        self::assertEqualsWithDelta(10.0, $result->indexPercent, 1e-6);
    }

    /**
     * Créé en cours d'année : la comparaison part de la veille du premier achat, donc du 19/11/2026.
     */
    public function testPartDeLaVeilleDuPremierEvenementQuandLePortefeuilleEstPlusRecent(): void
    {
        $this->createdOn('2026-11-20');
        $this->quote($this->cac, ['2025-12-31' => 7000, '2026-11-19' => 8000, '2026-12-04' => 8200]);
        $this->quote($this->lvc, ['2026-12-04' => 44]);
        $this->buy('2026-12-01', 50, 40);

        $result = $this->periodPerformance();

        self::assertSame('2026-11-19', $result->startDate->format('Y-m-d'));
        self::assertEqualsWithDelta(10000.0, $result->startEquity, 1e-6);
        self::assertEqualsWithDelta(10200.0, $result->endEquity, 1e-6);
        self::assertEqualsWithDelta(2.0, $result->portfolioPercent, 1e-6);
        self::assertEqualsWithDelta(2.5, $result->indexPercent, 1e-6);
        self::assertEqualsWithDelta(-0.5, $result->gapPoints(), 1e-6);
    }

    /**
     * Un achat antidaté avant la création du portefeuille avance la date de départ.
     */
    public function testUnAchatAntidateAvanceLaDateDeDepart(): void
    {
        $this->createdOn('2026-11-20');
        $this->quote($this->cac, ['2026-03-09' => 7500, '2026-12-04' => 8250]);
        $this->quote($this->lvc, ['2026-12-04' => 44]);
        $this->buy('2026-03-10', 50, 40);

        self::assertSame('2026-03-09', $this->periodPerformance()->startDate->format('Y-m-d'));
    }

    /**
     * La valeur de fin compte les mouvements jusqu'à aujourd'hui, alors que la dernière séance est plus ancienne : un apport
     * fait entre les deux n'est pas un gain, et il ne pèse pas dans la période. Dates relatives à aujourd'hui, car le
     * calcul de la valeur de fin s'arrête à l'horloge.
     */
    public function testUnMouvementPosterieurALaDerniereSeanceNEstPasUnGain(): void
    {
        $lastQuote = new \DateTimeImmutable('-5 days');
        $this->createdOn($lastQuote->modify('-10 days')->format('Y-m-d'));
        $this->quote($this->cac, [$lastQuote->modify('-11 days')->format('Y-m-d') => 8000, $lastQuote->format('Y-m-d') => 8000]);
        $this->quote($this->lvc, [$lastQuote->format('Y-m-d') => 40]);
        $this->move(CashMovementType::DEPOSIT, '1000.00', (new \DateTimeImmutable('-2 days'))->format('Y-m-d'));

        $result = $this->periodPerformance();

        self::assertEqualsWithDelta(11000.0, $result->endEquity, 1e-6);
        self::assertEqualsWithDelta(1000.0, $result->netFlows, 1e-6);
        self::assertEqualsWithDelta(0.0, $result->gain, 1e-6);
        self::assertEqualsWithDelta(0.0, $result->portfolioPercent, 1e-6);
    }

    public function testSansCoursDeLIndiceAuDepartLaComparaisonEstAbsente(): void
    {
        $this->createdOn('2025-06-01');
        // L'historique du CAC commence après le 31/12/2025
        $this->quote($this->cac, ['2026-03-02' => 7000, '2026-12-04' => 7700]);
        $this->quote($this->lvc, ['2026-12-04' => 50]);

        self::assertNull($this->performance()->periodPerformance);
    }

    public function testDesPartsSansCotationAuDepartRendentLaComparaisonAbsente(): void
    {
        $this->createdOn('2025-06-01');
        $this->quote($this->cac, ['2025-12-31' => 7000, '2026-12-04' => 7700]);
        // Le LVC n'est coté qu'à partir de 2026 alors que des parts sont détenues au 31/12/2025
        $this->quote($this->lvc, ['2026-12-04' => 50]);
        $this->buy('2025-12-01', 100, 40);

        self::assertNull($this->performance()->periodPerformance);
    }

    public function testUnPortefeuilleCreeApresLaDerniereSeanceNEstPasCompare(): void
    {
        $this->createdOn('2026-12-10');
        $this->quote($this->cac, ['2026-12-09' => 8000, '2026-12-04' => 8000]);
        $this->quote($this->lvc, ['2026-12-04' => 40]);

        self::assertNull($this->performance()->periodPerformance);
    }

    private function periodPerformance(): PeriodPerformance
    {
        $result = $this->performance()->periodPerformance;
        self::assertNotNull($result);

        return $result;
    }

    private function performance(): Performance
    {
        $this->entityManager->flush();
        $performance = self::getContainer()->get(PerformanceData::class)->build($this->plan);
        self::assertNotNull($performance);

        return $performance;
    }

    /**
     * La date de création est celle de l'horloge : on la fixe pour que l'essai ne dépende pas du jour où il tourne.
     */
    private function createdOn(string $date): void
    {
        (new \ReflectionProperty(Portfolio::class, 'createdAt'))->setValue($this->portfolio, new \DateTimeImmutable($date.' 12:00'));
    }

    /**
     * @param array<string, int|float> $closes Clôture par date
     */
    private function quote(Instrument $instrument, array $closes): void
    {
        $this->quoteRepository->upsert($instrument, array_map(
            static fn (string $date, int|float $close): QuoteData => new QuoteData(new \DateTimeImmutable($date), $close, $close, $close, $close),
            array_keys($closes),
            $closes,
        ));
    }

    private function buy(string $date, int $quantity, float $price): void
    {
        self::getContainer()->get(ManualTrade::class)->addPosition(
            $this->plan,
            new ManualPosition(new \DateTimeImmutable($date), $quantity, $price, 7600.0, true, fees: 0.0),
        );
    }

    private function move(CashMovementType $type, string $amount, string $date): void
    {
        $this->entityManager->persist(
            (new CashMovement())->setPortfolio($this->portfolio)->setType($type)->setAmount($amount)->setValueDate(new \DateTimeImmutable($date)),
        );
    }
}
