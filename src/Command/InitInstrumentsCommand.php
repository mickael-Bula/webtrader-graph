<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Instrument;
use App\Enum\InstrumentType;
use App\MarketData\EuronextCalendar;
use App\MarketData\FrankfurtCalendar;
use App\Repository\InstrumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Crée les instruments suivis par l'application. Ceux qui existent déjà ne sont pas modifiés.
 */
#[AsCommand(name: 'app:instruments:init', description: 'Crée les instruments suivis : CAC 40, LVC, DAX, or, Brent et EUR/USD')]
final class InitInstrumentsCommand extends Command
{
    /** Début de l'historique des cotations à importer */
    private const FIRST_QUOTE_DATE = '2015-01-01';

    public function __construct(
        private readonly InstrumentRepository $instrumentRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $cac = (new Instrument())
            ->setSymbol('^FCHI')
            ->setIsin('FR0003500008')
            ->setName('CAC 40')
            ->setType(InstrumentType::INDEX)
            ->setExchange(EuronextCalendar::EXCHANGE);
        $cac = $this->createIfMissing($cac, $io);

        $lvc = (new Instrument())
            ->setSymbol('LVC.PA')
            ->setIsin('FR0010592014')
            ->setName('Amundi CAC 40 Daily (2x) Leveraged UCITS ETF Acc')
            ->setType(InstrumentType::ETF)
            ->setExchange(EuronextCalendar::EXCHANGE)
            ->setLeverage('2.00')
            ->setUnderlying($cac);
        $this->createIfMissing($lvc, $io);

        $dax = (new Instrument())
            ->setSymbol('^GDAXI')
            ->setIsin('DE0008469008')
            ->setName('DAX')
            ->setType(InstrumentType::INDEX)
            ->setExchange(FrankfurtCalendar::EXCHANGE)
            ->setExchangeTimezone('Europe/Berlin');
        $this->createIfMissing($dax, $io);

        // Sans place de cotation : ces marchés n'ont pas de calendrier, leurs séances manquantes ne sont pas cherchées
        $gold = (new Instrument())
            ->setSymbol('GC=F')
            ->setName('Or')
            ->setType(InstrumentType::COMMODITY)
            ->setCurrency('USD')
            ->setExchangeTimezone('America/New_York');
        $this->createIfMissing($gold, $io);

        $brent = (new Instrument())
            ->setSymbol('BZ=F')
            ->setName('Pétrole Brent')
            ->setType(InstrumentType::COMMODITY)
            ->setCurrency('USD')
            ->setExchangeTimezone('America/New_York');
        $this->createIfMissing($brent, $io);

        // Prix d'un euro en dollars
        $euroDollar = (new Instrument())
            ->setSymbol('EURUSD=X')
            ->setName('EUR/USD')
            ->setType(InstrumentType::CURRENCY)
            ->setCurrency('USD')
            ->setExchangeTimezone('Europe/London');
        $this->createIfMissing($euroDollar, $io);

        $this->entityManager->flush();

        $io->success('Les instruments sont prêts.');

        return Command::SUCCESS;
    }

    /**
     * Retourne l'instrument déjà enregistré sous ce symbole ou, à défaut, celui fourni.
     */
    private function createIfMissing(Instrument $instrument, SymfonyStyle $io): Instrument
    {
        $existing = $this->instrumentRepository->findOneBy(['symbol' => $instrument->getSymbol()]);

        if (null !== $existing) {
            $io->writeln(sprintf('%s : existe déjà', $existing->getSymbol()));

            return $existing;
        }

        $instrument->setFirstQuoteDate(new \DateTimeImmutable(self::FIRST_QUOTE_DATE));
        $this->entityManager->persist($instrument);
        $io->writeln(sprintf('%s : créé', $instrument->getSymbol()));

        return $instrument;
    }
}
