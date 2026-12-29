<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Instrument;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Tests\Integration\Engine\EngineTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Le plan du moteur, avec quelques séances de fin 2025 à début 2026 : deux départs, 2025 et 2026.
 */
final class RefreshSimulationsCommandTest extends EngineTestCase
{
    public function testCalculeLesSimulationsPuisLesLaisseEnCache(): void
    {
        $this->importQuotes();

        $first = $this->executeCommand();
        $second = $this->executeCommand();

        $first->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression(sprintf('/^Plan %d : 2 simulations calculées \(2025 à 2026\), en \d+,\d s$/', $this->plan->getId()), trim($first->getDisplay()));
        $second->assertCommandIsSuccessful();
        self::assertSame(sprintf('Plan %d : simulations déjà à jour (2025 à 2026)', $this->plan->getId()), trim($second->getDisplay()));
    }

    public function testRecalculeSurDemande(): void
    {
        $this->importQuotes();
        $this->executeCommand();

        $tester = $this->executeCommand(['--force' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 simulations calculées', $tester->getDisplay());
    }

    public function testSignaleUneSimulationImpossible(): void
    {
        // Avec un levier de 30, la limite du premier seuil (-6 %) est négative
        $this->vehicle()->setLeverage('30.00');
        $this->importQuotes();

        $tester = $this->executeCommand();

        // Les autres départs, et la comparaison avec le CAC, restent disponibles
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Départ 2025 : Le seuil', $tester->getDisplay());
    }

    public function testSansCotationIlNYARienAFaire(): void
    {
        $tester = $this->executeCommand();

        $tester->assertCommandIsSuccessful();
        self::assertSame(sprintf('Plan %d : aucune cotation à simuler', $this->plan->getId()), trim($tester->getDisplay()));
    }

    public function testSansPlanActifIlNYARienAFaire(): void
    {
        $this->plan->setIsEnabled(false);
        $this->entityManager->flush();

        $tester = $this->executeCommand();

        $tester->assertCommandIsSuccessful();
        self::assertSame('Aucun plan actif.', trim($tester->getDisplay()));
    }

    public function testEchoueSansLvc(): void
    {
        $this->vehicle()->setSymbol('AUTRE.PA');
        $this->entityManager->flush();

        $tester = $this->executeCommand();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString("L'instrument LVC.PA n'existe pas", $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function executeCommand(array $options = []): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:simulation:refresh'));
        $tester->execute($options);

        return $tester;
    }

    private function vehicle(): Instrument
    {
        return $this->plan->getVehicle() ?? self::fail();
    }

    private function importQuotes(): void
    {
        $this->entityManager->flush();
        $vehicle = $this->vehicle();
        $underlying = $vehicle->getUnderlying() ?? self::fail();
        $cacQuotes = [];
        $lvcQuotes = [];
        foreach (['2024-12-31' => [7400, 19.0], '2025-06-02' => [7800, 20.0], '2025-12-31' => [8000, 21.0], '2026-01-02' => [8100, 21.5]] as $date => [$cac, $lvc]) {
            $tradingDate = new \DateTimeImmutable($date);
            $cacQuotes[] = new QuoteData($tradingDate, $cac, $cac, $cac, $cac);
            $lvcQuotes[] = new QuoteData($tradingDate, $lvc, $lvc, $lvc, $lvc);
        }

        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($underlying, $cacQuotes);
        $quoteRepository->upsert($vehicle, $lvcQuotes);
    }
}
