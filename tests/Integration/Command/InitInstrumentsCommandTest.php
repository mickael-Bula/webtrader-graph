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

    public function testCreeLeCacEtLeLvc(): void
    {
        $this->commandTester->execute([]);

        $this->commandTester->assertCommandIsSuccessful();
        $this->entityManager->clear();
        self::assertSame(2, $this->instrumentRepository->count());

        $cac = $this->findInstrument('^FCHI');
        self::assertSame(InstrumentType::INDEX, $cac->getType());
        self::assertSame('1.00', $cac->getLeverage());
        self::assertNull($cac->getUnderlying());

        $lvc = $this->findInstrument('LVC.PA');
        self::assertSame(InstrumentType::ETF, $lvc->getType());
        self::assertSame('2.00', $lvc->getLeverage());
        self::assertSame($cac, $lvc->getUnderlying());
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
        self::assertSame(2, $this->instrumentRepository->count());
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
