<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Instrument;
use App\Enum\InstrumentType;
use App\Repository\InstrumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class InitInstrumentsCommandTest extends KernelTestCase
{
    private CommandTester $commandTester;
    private InstrumentRepository $instrumentRepository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->commandTester = new CommandTester($application->find('app:instruments:init'));
        $this->instrumentRepository = self::getContainer()->get(InstrumentRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testCreeLeCacLeLvcEtLeDax(): void
    {
        $this->commandTester->execute([]);

        $this->commandTester->assertCommandIsSuccessful();
        $this->entityManager->clear();
        self::assertSame(6, $this->instrumentRepository->count());

        $cac = $this->findInstrument('^FCHI');
        self::assertSame(InstrumentType::INDEX, $cac->getType());
        self::assertSame('1.00', $cac->getLeverage());
        self::assertNull($cac->getUnderlying());
        self::assertSame('PAR', $cac->getExchange());
        self::assertSame('2015-01-01', $cac->getFirstQuoteDate()?->format('Y-m-d'));

        $lvc = $this->findInstrument('LVC.PA');
        self::assertSame(InstrumentType::ETF, $lvc->getType());
        self::assertSame('2.00', $lvc->getLeverage());
        self::assertSame($cac, $lvc->getUnderlying());
        self::assertSame('PAR', $lvc->getExchange());

        $dax = $this->findInstrument('^GDAXI');
        self::assertSame(InstrumentType::INDEX, $dax->getType());
        self::assertSame('1.00', $dax->getLeverage());
        self::assertNull($dax->getUnderlying());
        self::assertSame('GER', $dax->getExchange());
        self::assertSame('Europe/Berlin', $dax->getExchangeTimezone());
        self::assertSame('2015-01-01', $dax->getFirstQuoteDate()?->format('Y-m-d'));
    }

    public function testCreeLOrLeBrentEtLEuroDollarCotesEnDollarsSansPlaceDeCotation(): void
    {
        $this->commandTester->execute([]);

        $this->entityManager->clear();
        $expected = [
            'GC=F' => ['Or', InstrumentType::COMMODITY, 'America/New_York'],
            'BZ=F' => ['Pétrole Brent', InstrumentType::COMMODITY, 'America/New_York'],
            'EURUSD=X' => ['EUR/USD', InstrumentType::CURRENCY, 'Europe/London'],
        ];
        foreach ($expected as $symbol => [$name, $type, $timezone]) {
            $instrument = $this->findInstrument($symbol);
            self::assertSame($name, $instrument->getName());
            self::assertSame($type, $instrument->getType());
            self::assertSame('USD', $instrument->getCurrency());
            self::assertSame($timezone, $instrument->getExchangeTimezone());
            self::assertNull($instrument->getExchange());
            self::assertNull($instrument->getUnderlying());
            self::assertSame('1.00', $instrument->getLeverage());
            self::assertSame('2015-01-01', $instrument->getFirstQuoteDate()?->format('Y-m-d'));
        }
    }

    public function testAjouteLeDaxAuxInstrumentsExistants(): void
    {
        $this->commandTester->execute([]);
        $this->entityManager->remove($this->findInstrument('^GDAXI'));
        $this->entityManager->flush();

        $this->commandTester->execute([]);

        self::assertStringContainsString('^FCHI : existe déjà', $this->commandTester->getDisplay());
        self::assertStringContainsString('^GDAXI : créé', $this->commandTester->getDisplay());
        self::assertSame(6, $this->instrumentRepository->count());
    }

    public function testLesInstrumentsCreesSontValides(): void
    {
        $this->commandTester->execute([]);

        $validator = self::getContainer()->get(ValidatorInterface::class);
        foreach ($this->instrumentRepository->findAll() as $instrument) {
            self::assertCount(0, $validator->validate($instrument), (string) $instrument->getSymbol());
        }
    }

    public function testNeModifiePasUnInstrumentExistant(): void
    {
        $cac = (new Instrument())
            ->setSymbol('^FCHI')
            ->setName('Nom personnalisé')
            ->setType(InstrumentType::INDEX);
        $this->entityManager->persist($cac);
        $this->entityManager->flush();

        $this->commandTester->execute([]);
        $this->commandTester->execute([]);

        $this->entityManager->clear();
        self::assertSame(6, $this->instrumentRepository->count());
        $cac = $this->findInstrument('^FCHI');
        self::assertSame('Nom personnalisé', $cac->getName());
        self::assertSame($cac, $this->findInstrument('LVC.PA')->getUnderlying());
    }

    private function findInstrument(string $symbol): Instrument
    {
        $instrument = $this->instrumentRepository->findOneBy(['symbol' => $symbol]);
        self::assertNotNull($instrument, sprintf("L'instrument %s est absent.", $symbol));

        return $instrument;
    }
}
