<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\MarketHoliday;
use App\MarketData\EuronextCalendar;
use App\MarketData\FrankfurtCalendar;
use App\Repository\MarketHolidayRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class InitCalendarCommandTest extends KernelTestCase
{
    private CommandTester $commandTester;
    private MarketHolidayRepository $marketHolidayRepository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->commandTester = new CommandTester($application->find('app:calendar:init'));
        $this->marketHolidayRepository = self::getContainer()->get(MarketHolidayRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testEnregistreLesFeriesDesAnneesDemandees(): void
    {
        $this->commandTester->execute(['--from' => '2025', '--to' => '2026']);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Paris : 12 jour(s) férié(s) ajouté(s) de 2025 à 2026, 0 déjà présent(s)', $this->getDisplay());
        self::assertStringContainsString('Francfort : 16 jour(s) férié(s) ajouté(s) de 2025 à 2026, 0 déjà présent(s)', $this->getDisplay());
        self::assertSame(12, $this->marketHolidayRepository->count(['exchange' => EuronextCalendar::EXCHANGE]));
        self::assertSame(16, $this->marketHolidayRepository->count(['exchange' => FrankfurtCalendar::EXCHANGE]));

        self::assertSame(['2026-12-25', '2026-12-26'], $this->decemberDates(EuronextCalendar::EXCHANGE));
        self::assertSame(['2026-12-24', '2026-12-25', '2026-12-26', '2026-12-31'], $this->decemberDates(FrankfurtCalendar::EXCHANGE));
    }

    public function testVaParDefautDe2015ALAnneeProchaine(): void
    {
        $this->commandTester->execute([]);

        $this->commandTester->assertCommandIsSuccessful();
        $nextYear = (int) date('Y') + 1;
        $yearCount = $nextYear - 2015 + 1;
        self::assertSame(6 * $yearCount, $this->marketHolidayRepository->count(['exchange' => EuronextCalendar::EXCHANGE]));
        // À Francfort, deux fériés de plus par an de 2015 à 2021, et un de plus en 2017
        self::assertSame(8 * $yearCount + 2 * 7 + 1, $this->marketHolidayRepository->count(['exchange' => FrankfurtCalendar::EXCHANGE]));
        foreach ([EuronextCalendar::EXCHANGE, FrankfurtCalendar::EXCHANGE] as $exchange) {
            self::assertNotNull($this->findHoliday($exchange, '2015-01-01'));
            self::assertNotNull($this->findHoliday($exchange, sprintf('%d-12-26', $nextYear)));
        }
    }

    public function testLesJoursCreesSontValides(): void
    {
        $this->commandTester->execute(['--from' => '2026', '--to' => '2026']);

        $validator = self::getContainer()->get(ValidatorInterface::class);
        foreach ($this->marketHolidayRepository->findAll() as $holiday) {
            self::assertCount(0, $validator->validate($holiday), (string) $holiday->getDate()?->format('Y-m-d'));
        }
    }

    public function testNeModifiePasUnJourExistant(): void
    {
        $christmas = (new MarketHoliday())
            ->setExchange(EuronextCalendar::EXCHANGE)
            ->setDate(new \DateTimeImmutable('2026-12-25'))
            ->setLabel('Libellé personnalisé');
        $exceptionalClosure = (new MarketHoliday())
            ->setExchange(EuronextCalendar::EXCHANGE)
            ->setDate(new \DateTimeImmutable('2026-09-11'))
            ->setLabel('Fermeture exceptionnelle');
        $this->entityManager->persist($christmas);
        $this->entityManager->persist($exceptionalClosure);
        $this->entityManager->flush();

        $this->commandTester->execute(['--from' => '2026', '--to' => '2026']);
        self::assertStringContainsString('Paris : 5 jour(s) férié(s) ajouté(s) de 2026 à 2026, 1 déjà présent(s)', $this->getDisplay());
        self::assertStringContainsString('Francfort : 8 jour(s) férié(s) ajouté(s) de 2026 à 2026, 0 déjà présent(s)', $this->getDisplay());
        $this->commandTester->execute(['--from' => '2026', '--to' => '2026']);
        self::assertStringContainsString('Paris : 0 jour(s) férié(s) ajouté(s) de 2026 à 2026, 6 déjà présent(s)', $this->getDisplay());
        self::assertStringContainsString('Francfort : 0 jour(s) férié(s) ajouté(s) de 2026 à 2026, 8 déjà présent(s)', $this->getDisplay());

        $this->entityManager->clear();
        self::assertSame(7, $this->marketHolidayRepository->count(['exchange' => EuronextCalendar::EXCHANGE]));
        self::assertSame('Libellé personnalisé', $this->findHoliday(EuronextCalendar::EXCHANGE, '2026-12-25')?->getLabel());
        self::assertSame('Noël', $this->findHoliday(FrankfurtCalendar::EXCHANGE, '2026-12-25')?->getLabel());
    }

    /**
     * @param array<string, string> $options
     */
    #[TestWith([['--from' => '15']], 'année sur deux chiffres')]
    #[TestWith([['--to' => 'demain']], 'texte')]
    #[TestWith([['--from' => '2026', '--to' => '2025']], 'années inversées')]
    public function testRefuseDesAnneesInvalides(array $options): void
    {
        $this->commandTester->execute($options);

        self::assertSame(Command::INVALID, $this->commandTester->getStatusCode());
        self::assertSame(0, $this->marketHolidayRepository->count());
    }

    private function findHoliday(string $exchange, string $date): ?MarketHoliday
    {
        return $this->marketHolidayRepository->findOneBy(['exchange' => $exchange, 'date' => new \DateTimeImmutable($date)]);
    }

    /**
     * @return list<string> Jours fermés en décembre 2026
     */
    private function decemberDates(string $exchange): array
    {
        $dates = $this->marketHolidayRepository->findDatesBetween($exchange, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'));

        return array_map(static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'), $dates);
    }

    /**
     * Retourne la sortie sur une seule ligne : SymfonyStyle coupe les longs messages.
     */
    private function getDisplay(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->commandTester->getDisplay());
    }
}
