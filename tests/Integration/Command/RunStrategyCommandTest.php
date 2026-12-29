<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Engine\CycleOpener;
use App\Entity\Portfolio;
use App\Entity\QuoteGap;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\AccountType;
use App\MarketData\QuoteData;
use App\Repository\QuoteRepository;
use App\Tests\Integration\Engine\EngineTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Plan traité jusqu'au 4 décembre, avec des ordres à 19,36 €, 18,48 € et 17,60 €.
 */
final class RunStrategyCommandTest extends EngineTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->start($this->plan);
    }

    public function testTraiteLesNouvellesSeances(): void
    {
        $this->importDay('2026-12-07', 7900, 21.5, 21.4);
        $this->importDay('2026-12-08', 7500, 19.3, 19.2);

        $tester = $this->executeCommand();

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString(sprintf("Plan %d (LVC.PA) : 2 séances traitées (jusqu'au 08/12/2026)", $this->plan->getId()), $display);
        self::assertStringContainsString('  08/12/2026  Achat de 39 LVC.PA à 19,30 €', $display);
        self::assertStringContainsString("  08/12/2026  Ordre d'achat à saisir", $display);
        // Les ordres initiaux, du 4 décembre, ne sont pas rappelés
        self::assertStringNotContainsString('04/12/2026', $display);
    }

    public function testRelancerLaCommandeNeChangeRien(): void
    {
        $this->importDay('2026-12-07', 7500, 19.3, 19.2);
        $this->executeCommand();

        $tester = $this->executeCommand();

        $tester->assertCommandIsSuccessful();
        self::assertSame(sprintf('Plan %d (LVC.PA) : aucune nouvelle séance', $this->plan->getId()), trim($tester->getDisplay()));
    }

    public function testSignaleLesSeancesSuspenduesParUneSeanceManquante(): void
    {
        $this->importDay('2026-12-07', 7900, 21.5, 21.4);
        $this->importDay('2026-12-09', 7500, 19.3, 19.2);
        $gap = (new QuoteGap())->setInstrument($this->plan->getVehicle() ?? self::fail())->setTradingDate(new \DateTimeImmutable('2026-12-08'));
        $this->entityManager->persist($gap);
        $this->entityManager->flush();

        $tester = $this->executeCommand();

        $tester->assertCommandIsSuccessful();
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString(sprintf('Plan %d (LVC.PA) : 1 séance traitée (07/12/2026)', $this->plan->getId()), $display);
        self::assertStringContainsString(
            sprintf('Plan %d (LVC.PA) : séances suspendues à partir du 08/12/2026, cours manquant pour LVC.PA.', $this->plan->getId()),
            $display,
        );
    }

    public function testIgnoreUnPlanDesactive(): void
    {
        $this->importDay('2026-12-07', 7500, 19.3, 19.2);
        $this->plan->setIsEnabled(false);
        $this->entityManager->flush();

        $tester = $this->executeCommand();

        $tester->assertCommandIsSuccessful();
        self::assertSame('Aucun plan actif.', trim($tester->getDisplay()));
    }

    public function testUnEchecNEmpechePasDeTraiterLesAutresPlans(): void
    {
        // Le premier plan échoue, après avoir commencé une transaction : sa ligne ne permet plus d'acheter une part
        $this->plan->setPositionSize('1.00');
        $other = $this->addPlan();
        $this->importDay('2026-12-07', 7900, 21.5, 21.4);

        $tester = $this->executeCommand();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString(sprintf('Plan %d (LVC.PA) : Une ligne de 1.00 €', $this->plan->getId()), $tester->getDisplay());
        self::assertStringContainsString(sprintf('Plan %d (LVC.PA) : 1 séance traitée (07/12/2026)', $other->getId()), $tester->getDisplay());

        $dates = $this->entityManager->getConnection()->fetchFirstColumn('SELECT last_processed_date FROM trading_plan ORDER BY id');
        self::assertSame(['2026-12-04', '2026-12-07'], $dates);
    }

    public function testSignaleUnPlanSansDateDeDepart(): void
    {
        $this->plan->setLastProcessedDate(null);
        $this->entityManager->flush();

        $tester = $this->executeCommand();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("Le plan n'a pas de date de départ", $tester->getDisplay());
    }

    private function executeCommand(): CommandTester
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('app:strategy:run'));
        $tester->execute([]);

        return $tester;
    }

    private function start(TradingPlan $plan): void
    {
        self::getContainer()->get(CycleOpener::class)->open($plan, 8000, $this->marketDay());
        $plan->setLastProcessedDate(new \DateTimeImmutable('2026-12-04'));
        $this->entityManager->flush();
    }

    private function addPlan(): TradingPlan
    {
        $plan = (new TradingPlan())->setVehicle($this->plan->getVehicle() ?? self::fail())->setPositionSize('750.00');
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('7500.00')->setAccountType(AccountType::PEA)->addTradingPlan($plan);
        $user = (new User())->setEmail('autre@example.com')->setPassword('inutilisé')->addPortfolio($portfolio);
        foreach ([$user, $portfolio, $plan] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->start($plan);

        return $plan;
    }

    private function importDay(string $date, float $underlyingClose, float $vehicleOpen, float $vehicleClose): void
    {
        $day = $this->marketDay($underlyingClose, $vehicleClose, date: $date);
        $vehicle = $this->plan->getVehicle() ?? self::fail();
        $quoteRepository = self::getContainer()->get(QuoteRepository::class);
        $quoteRepository->upsert($vehicle->getUnderlying() ?? self::fail(), [$day->underlying]);
        $quoteRepository->upsert($vehicle, [new QuoteData($day->date, $vehicleOpen, $vehicleOpen, $vehicleClose, $vehicleClose)]);
    }
}
