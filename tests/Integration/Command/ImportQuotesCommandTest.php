<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Instrument;
use App\Enum\InstrumentType;
use App\MarketData\MarketDataException;
use App\MarketData\QuoteData;
use App\MarketData\QuoteHistory;
use App\MarketData\YahooFinanceProvider;
use App\Repository\QuoteRepository;
use App\Tests\Double\FakeMarketDataProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportQuotesCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::mockTime('2026-12-07 19:00 Europe/Paris');
        self::bootKernel();
    }

    public function testImporteTousLesInstrumentsActifs(): void
    {
        $this->createInstrument('^FCHI');
        $this->createInstrument('LVC.PA');
        $this->createInstrument('LQQ.PA', isActive: false);
        $provider = new FakeMarketDataProvider($this->history('2026-12-04', '2026-12-07'), $this->history('2026-12-07'));

        $tester = $this->executeCommand($provider);

        $tester->assertCommandIsSuccessful();
        self::assertEqualsCanonicalizing(['^FCHI 2015-01-01 2026-12-07', 'LVC.PA 2015-01-01 2026-12-07'], $provider->requests);
        self::assertSame(3, self::getContainer()->get(QuoteRepository::class)->count());
        self::assertStringContainsString('2 cours ajoutés ou modifiés (du 01/01/2015 au 07/12/2026)', $tester->getDisplay());
    }

    public function testImporteUnSeulInstrumentDepuisUneDate(): void
    {
        $this->createInstrument('^FCHI');
        $this->createInstrument('LVC.PA');
        $provider = new FakeMarketDataProvider($this->history('2026-12-07'));

        $tester = $this->executeCommand($provider, ['symbol' => 'LVC.PA', '--from' => '2026-06-01']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(['LVC.PA 2026-06-01 2026-12-07'], $provider->requests);
    }

    public function testUnEchecNEmpechePasLesAutresImports(): void
    {
        $this->createInstrument('^FCHI');
        $this->createInstrument('LVC.PA');
        $provider = new FakeMarketDataProvider(new MarketDataException('Yahoo ne répond pas.'), $this->history('2026-12-07'));

        $tester = $this->executeCommand($provider);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Yahoo ne répond pas.', $tester->getDisplay());
        self::assertCount(2, $provider->requests);
        self::assertSame(1, self::getContainer()->get(QuoteRepository::class)->count());
    }

    public function testSignaleLesCoursEcartes(): void
    {
        $this->createInstrument('LVC.PA');
        $incoherent = new QuoteData(new \DateTimeImmutable('2026-12-04'), 45, 45, 45, 50);

        $tester = $this->executeCommand(new FakeMarketDataProvider(new QuoteHistory([$incoherent])));

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('04/12/2026', $tester->getDisplay());
    }

    #[TestWith(['01/06/2026'])]
    #[TestWith(['2026-02-31'])]
    #[TestWith(['hier'])]
    public function testRefuseUneDateInvalide(string $date): void
    {
        $this->createInstrument('LVC.PA');
        $provider = new FakeMarketDataProvider();

        $tester = $this->executeCommand($provider, ['--from' => $date]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame([], $provider->requests);
    }

    public function testRefuseUneDateFuture(): void
    {
        $this->createInstrument('LVC.PA');

        $tester = $this->executeCommand(new FakeMarketDataProvider(), ['--from' => '2027-01-01']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('01/01/2027', $tester->getDisplay());
    }

    public function testSignaleLAbsenceDInstrument(): void
    {
        $tester = $this->executeCommand(new FakeMarketDataProvider());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('app:instruments:init', $tester->getDisplay());
    }

    public function testSignaleUnSymboleInconnu(): void
    {
        $this->createInstrument('LVC.PA');

        $tester = $this->executeCommand(new FakeMarketDataProvider(), ['symbol' => 'INCONNU']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('INCONNU', $tester->getDisplay());
    }

    /**
     * @param array<string, string> $input
     */
    private function executeCommand(FakeMarketDataProvider $provider, array $input = []): CommandTester
    {
        // Aucun appel réel à Yahoo
        self::getContainer()->set(YahooFinanceProvider::class, $provider);
        self::assertNotNull(self::$kernel);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:quotes:import'));
        $tester->execute($input);

        return $tester;
    }

    private function createInstrument(string $symbol, bool $isActive = true): void
    {
        $instrument = (new Instrument())
            ->setSymbol($symbol)
            ->setName($symbol)
            ->setType(InstrumentType::ETF)
            ->setIsActive($isActive)
            ->setFirstQuoteDate(new \DateTimeImmutable('2015-01-01'));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($instrument);
        $entityManager->flush();
    }

    private function history(string ...$dates): QuoteHistory
    {
        $quotes = [];
        foreach ($dates as $date) {
            $quotes[] = new QuoteData(new \DateTimeImmutable($date), 45, 45, 45, 45);
        }

        return new QuoteHistory($quotes);
    }
}
