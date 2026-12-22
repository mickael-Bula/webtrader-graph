<?php

declare(strict_types=1);

namespace App\Tests\Integration\Simulation;

use App\Entity\TradingPlan;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Simulation\CachedSimulations;
use App\Simulation\YearSimulation;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CachedSimulationsTest extends SimulationTestCase
{
    private const CLOSES = [
        '2025-12-31' => [8000, 20.0],
        '2026-01-02' => [8100, 20.5],
    ];

    private CachedSimulations $cachedSimulations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachedSimulations = new CachedSimulations($this->runner(), new ArrayAdapter());
    }

    public function testCalculeUneFoisPuisLitLeCache(): void
    {
        $this->importQuotes(self::CLOSES);
        $plan = new TradingPlan();

        [$computed, $isComputed] = $this->cachedSimulations->refresh($plan);
        [$cached, $isRecomputed] = $this->cachedSimulations->refresh($plan);

        self::assertTrue($isComputed);
        self::assertFalse($isRecomputed);
        self::assertEquals($computed, $cached);
        self::assertSame([2026], array_map(static fn (YearSimulation $simulation): int => $simulation->year, $this->cachedSimulations->get($plan)));
    }

    public function testUneNouvelleSeanceRelanceLeCalcul(): void
    {
        [$cac, $lvc] = $this->importQuotes(self::CLOSES);
        $plan = new TradingPlan();
        $this->cachedSimulations->refresh($plan);

        $this->upsertQuotes($cac, $lvc, ['2026-01-05' => [8200, 21.0]]);
        [$simulations, $isComputed] = $this->cachedSimulations->refresh($plan);

        self::assertTrue($isComputed);
        self::assertArrayHasKey('2026-01-05', $simulations[0]->cac);
    }

    public function testUneSeancePasseeCombleeRelanceLeCalcul(): void
    {
        [$cac, $lvc] = $this->importQuotes(['2025-12-31' => [8000, 20.0], '2026-01-05' => [8200, 21.0]]);
        $this->ageQuotes();
        $plan = new TradingPlan();
        $this->cachedSimulations->refresh($plan);

        // La dernière séance reste le 5 janvier
        $this->upsertQuotes($cac, $lvc, ['2026-01-02' => [8100, 20.5]]);
        [$simulations, $isComputed] = $this->cachedSimulations->refresh($plan);

        self::assertTrue($isComputed);
        self::assertArrayHasKey('2026-01-02', $simulations[0]->cac);
    }

    public function testUnCoursCorrigeDuSousJacentRelanceLeCalcul(): void
    {
        [$cac] = $this->importQuotes(self::CLOSES);
        $this->ageQuotes();
        $plan = new TradingPlan();
        $version = $this->cachedSimulations->version($plan);
        $this->cachedSimulations->refresh($plan);

        // Même nombre de cotations : seule la date d'import change
        self::getContainer()->get(QuoteRepository::class)
            ->upsert($cac, [new QuoteData(new \DateTimeImmutable('2026-01-02'), 8150, 8150, 8150, 8150)]);

        self::assertNotSame($version, $this->cachedSimulations->version($plan));
        self::assertTrue($this->cachedSimulations->refresh($plan)[1]);
    }

    public function testUnCoursSupprimeRelanceLeCalcul(): void
    {
        $this->importQuotes(['2025-12-31' => [8000, 20.0], '2026-01-02' => [8100, 20.5], '2026-01-05' => [8200, 21.0]]);
        $plan = new TradingPlan();
        $this->cachedSimulations->refresh($plan);

        $this->entityManager->getConnection()->executeStatement("DELETE FROM quote WHERE trading_date = '2026-01-02'");

        self::assertTrue($this->cachedSimulations->refresh($plan)[1]);
    }

    public function testUnReimportIdentiqueNeRelancePasLeCalcul(): void
    {
        [$cac, $lvc] = $this->importQuotes(self::CLOSES);
        // Sans ce recul, une réécriture des cours donnerait la même date d'import, et passerait inaperçue
        $this->ageQuotes();
        $plan = new TradingPlan();
        $version = $this->cachedSimulations->version($plan);
        $this->cachedSimulations->refresh($plan);

        // Comme l'import du soir, qui retélécharge les derniers jours : les cours inchangés ne sont pas réécrits
        $this->upsertQuotes($cac, $lvc, self::CLOSES);

        self::assertSame($version, $this->cachedSimulations->version($plan));
        self::assertFalse($this->cachedSimulations->refresh($plan)[1]);
    }

    public function testUnAutreReglageRelanceLeCalcul(): void
    {
        $this->importQuotes(self::CLOSES);
        $this->cachedSimulations->refresh(new TradingPlan());

        self::assertTrue($this->cachedSimulations->refresh((new TradingPlan())->setSpread(3))[1]);
    }

    public function testLaTailleDesLignesDuPlanNeChangeRien(): void
    {
        $this->importQuotes(self::CLOSES);
        $this->cachedSimulations->refresh(new TradingPlan());

        // La simulation impose ses lignes de 5 %
        self::assertFalse($this->cachedSimulations->refresh((new TradingPlan())->setPositionSize('750.00'))[1]);
    }

    public function testUnRecalculPeutEtreForce(): void
    {
        $this->importQuotes(self::CLOSES);
        $plan = new TradingPlan();
        $this->cachedSimulations->refresh($plan);

        self::assertTrue($this->cachedSimulations->refresh($plan, force: true)[1]);
    }

    public function testLaVersionNeChangeQuAvecUneSeanceOuUnReglage(): void
    {
        [$cac, $lvc] = $this->importQuotes(self::CLOSES);
        $version = $this->cachedSimulations->version(new TradingPlan());

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $version);
        self::assertSame($version, $this->cachedSimulations->version(new TradingPlan()));
        // La simulation impose ses lignes de 5 %
        self::assertSame($version, $this->cachedSimulations->version((new TradingPlan())->setPositionSize('750.00')));
        self::assertNotSame($version, $this->cachedSimulations->version((new TradingPlan())->setSpread(3)));

        $this->upsertQuotes($cac, $lvc, ['2026-01-05' => [8200, 21.0]]);
        self::assertNotSame($version, $this->cachedSimulations->version(new TradingPlan()));
    }

    public function testLaVersionNeLancePasLeCalcul(): void
    {
        $this->importQuotes(self::CLOSES);
        $plan = new TradingPlan();

        $this->cachedSimulations->version($plan);

        self::assertTrue($this->cachedSimulations->refresh($plan)[1]);
    }

    public function testSansCotationIlNYAPasDeVersion(): void
    {
        $this->instruments();

        self::assertNull($this->cachedSimulations->version(new TradingPlan()));
    }

    public function testSansCotationIlNYARienACalculer(): void
    {
        $this->instruments();

        self::assertSame([[], false], $this->cachedSimulations->refresh(new TradingPlan()));
    }

    public function testSansLvcLeCalculEstImpossible(): void
    {
        $this->expectException(\DomainException::class);

        $this->cachedSimulations->get(new TradingPlan());
    }

    /**
     * Recule d'un jour la date d'import des cours déjà enregistrés. Le test tient en une transaction, où CURRENT_TIMESTAMP
     * ne change pas : sans cela, une correction aurait la même date d'import que l'import initial, ce qui n'arrive pas en
     * production, où chaque import a sa propre transaction. À appeler juste après l'import initial, avant de relever la
     * version ou de remplir le cache : ils datent eux aussi de « la veille ».
     */
    private function ageQuotes(): void
    {
        $this->entityManager->getConnection()->executeStatement("UPDATE quote SET imported_at = imported_at - INTERVAL '1 day'");
    }
}
