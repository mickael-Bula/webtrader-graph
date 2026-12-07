<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Instrument;
use App\Enum\ImportStatus;
use App\MarketData\QuoteImporter;
use App\Repository\InstrumentRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:quotes:import', description: 'Importe les cotations des instruments actifs')]
final class ImportQuotesCommand extends Command
{
    public function __construct(
        private readonly InstrumentRepository $instrumentRepository,
        private readonly QuoteImporter $quoteImporter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('symbol', InputArgument::OPTIONAL, "Symbole d'un seul instrument à importer (ex. LVC.PA)")
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Première séance à importer (AAAA-MM-JJ) ; par défaut, reprend à la dernière séance connue');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $from = null;
        $fromOption = $input->getOption('from');
        if (null !== $fromOption) {
            $from = $this->parseDate($fromOption);
            if (null === $from) {
                $io->error(sprintf('« %s » n\'est pas une date valide (format attendu : AAAA-MM-JJ).', $fromOption));

                return Command::INVALID;
            }
        }

        $symbol = $input->getArgument('symbol');
        $criteria = ['isActive' => true] + (null === $symbol ? [] : ['symbol' => $symbol]);
        $instruments = $this->instrumentRepository->findBy($criteria, ['symbol' => 'ASC']);
        if ([] === $instruments) {
            $io->error(null === $symbol
                ? 'Aucun instrument actif. Lancer d\'abord : php bin/console app:instruments:init'
                : sprintf('Aucun instrument actif avec le symbole « %s ».', $symbol));

            return Command::FAILURE;
        }

        $isSuccessful = true;
        foreach ($instruments as $instrument) {
            // Un échec n'empêche pas d'importer les instruments suivants
            $isSuccessful = $this->import($instrument, $from, $io) && $isSuccessful;
        }

        return $isSuccessful ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return bool Faux si l'import a échoué
     */
    private function import(Instrument $instrument, ?\DateTimeImmutable $from, SymfonyStyle $io): bool
    {
        try {
            $import = $this->quoteImporter->import($instrument, $from);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return false;
        }

        if (ImportStatus::FAILED === $import->getStatus()) {
            $io->error(sprintf('%s : %s', $instrument->getSymbol(), $import->getError()));

            return false;
        }

        $io->writeln(sprintf(
            '%s : %d cours ajoutés ou modifiés (du %s au %s)',
            $instrument->getSymbol(),
            $import->getRowsUpserted(),
            $import->getRequestedFrom()?->format('d/m/Y'),
            $import->getRequestedTo()?->format('d/m/Y'),
        ));
        if (ImportStatus::PARTIAL === $import->getStatus()) {
            $io->warning(sprintf('%s : %s', $instrument->getSymbol(), $import->getError()));
        }

        return true;
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // La seconde vérification refuse les dates comme le 31 février, que PHP reporte au mois suivant
        return false !== $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
