<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Instrument;
use App\Entity\QuoteGap;
use App\Enum\GapStatus;
use App\Enum\InstrumentType;
use App\Repository\QuoteGapRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class QuoteGapsCommandTest extends KernelTestCase
{
    private CommandTester $commandTester;
    private QuoteGapRepository $quoteGapRepository;
    private EntityManagerInterface $entityManager;
    private Instrument $cac;
    private Instrument $lvc;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->commandTester = new CommandTester($application->find('app:quotes:gaps'));
        $this->quoteGapRepository = self::getContainer()->get(QuoteGapRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $this->cac = $this->createInstrument('^FCHI', InstrumentType::INDEX);
        $this->lvc = $this->createInstrument('LVC.PA', InstrumentType::ETF);
    }

    public function testSignaleQuIlNeManqueAucuneSeance(): void
    {
        $this->commandTester->execute([]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Aucune séance manquante.', $this->commandTester->getDisplay());
    }

    public function testListeLesSeancesEncoreManquantes(): void
    {
        $this->createGap($this->lvc, '2026-12-18');
        $this->createGap($this->cac, '2015-12-31');
        $this->createGap($this->lvc, '2015-05-25')->ignore('Aucune source', new \DateTimeImmutable());
        $this->entityManager->flush();

        $this->commandTester->execute([]);

        $this->commandTester->assertCommandIsSuccessful();
        $display = $this->commandTester->getDisplay();
        self::assertMatchesRegularExpression('/\^FCHI\s+31\/12\/2015.*LVC\.PA\s+18\/12\/2026/s', $display);
        self::assertStringNotContainsString('25/05/2015', $display);
        self::assertStringContainsString('2 séance(s) manquante(s)', $display);
    }

    public function testAfficheLaDateDeDetectionDansLeFuseauDePhp(): void
    {
        $this->createGap($this->lvc, '2026-12-18');
        $this->entityManager->flush();
        // Comme sur le serveur : PHP à l'heure de Paris, PostgreSQL qui renvoie les dates en UTC
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("SET TIME ZONE 'UTC'");
        $connection->executeStatement("UPDATE quote_gap SET detected_at = '2026-12-22 17:52:00+00'");
        $this->entityManager->clear();
        $defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $this->commandTester->execute([]);
        } finally {
            date_default_timezone_set($defaultTimezone);
        }

        self::assertStringContainsString('22/12/2026 18:52', $this->commandTester->getDisplay());
    }

    public function testListeLesSeancesDUnSeulInstrument(): void
    {
        $this->createGap($this->lvc, '2026-12-18');
        $this->createGap($this->cac, '2015-12-31');
        $this->entityManager->flush();

        $this->commandTester->execute(['symbol' => 'LVC.PA']);

        $display = $this->commandTester->getDisplay();
        self::assertStringContainsString('18/12/2026', $display);
        self::assertStringNotContainsString('31/12/2015', $display);
    }

    public function testEcarteUneSeanceManquante(): void
    {
        $this->createGap($this->cac, '2015-12-31');
        $this->entityManager->flush();

        $this->commandTester->execute(['symbol' => '^FCHI', '--ignore' => '2015-12-31', '--note' => '  Absente chez Yahoo et Euronext  ']);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Séance du 31/12/2015 écartée pour ^FCHI.', $this->commandTester->getDisplay());
        $this->entityManager->clear();
        $gap = $this->quoteGapRepository->findOneBy([]);
        self::assertSame(GapStatus::IGNORED, $gap?->getStatus());
        self::assertSame('Absente chez Yahoo et Euronext', $gap->getNote());
        self::assertNotNull($gap->getResolvedAt());
    }

    /**
     * @param array<string, string> $input
     */
    #[TestWith([['--ignore' => '2015-12-31', '--note' => 'Motif']], 'sans symbole')]
    #[TestWith([['symbol' => '^FCHI', '--ignore' => '2015-12-31']], 'sans motif')]
    #[TestWith([['symbol' => '^FCHI', '--ignore' => '2015-12-31', '--note' => ' ']], 'motif vide')]
    #[TestWith([['symbol' => '^FCHI', '--ignore' => '31/12/2015', '--note' => 'Motif']], 'date mal écrite')]
    #[TestWith([['symbol' => '^FCHI', '--ignore' => '2015-02-30', '--note' => 'Motif']], 'date inexistante')]
    public function testRefuseUneDemandeIncomplete(array $input): void
    {
        $this->createGap($this->cac, '2015-12-31');
        $this->entityManager->flush();

        $this->commandTester->execute($input);

        self::assertSame(Command::INVALID, $this->commandTester->getStatusCode());
        $this->entityManager->clear();
        self::assertSame(GapStatus::OPEN, $this->quoteGapRepository->findOneBy([])?->getStatus());
    }

    public function testRefuseDEcarterUneSeanceQuiNeManquePas(): void
    {
        $this->createGap($this->cac, '2015-12-31');
        $this->entityManager->flush();

        $this->commandTester->execute(['symbol' => 'LVC.PA', '--ignore' => '2015-12-31', '--note' => 'Motif']);

        self::assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
        self::assertStringContainsString("Le 31/12/2015 n'est pas une séance manquante de LVC.PA.", $this->commandTester->getDisplay());
    }

    public function testRefuseUnSymboleInconnu(): void
    {
        $this->commandTester->execute(['symbol' => 'XXX']);

        self::assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
    }

    private function createInstrument(string $symbol, InstrumentType $type): Instrument
    {
        $instrument = (new Instrument())->setSymbol($symbol)->setName($symbol)->setType($type);
        $this->entityManager->persist($instrument);
        $this->entityManager->flush();

        return $instrument;
    }

    private function createGap(Instrument $instrument, string $date): QuoteGap
    {
        $gap = (new QuoteGap())->setInstrument($instrument)->setTradingDate(new \DateTimeImmutable($date));
        $this->entityManager->persist($gap);

        return $gap;
    }
}
