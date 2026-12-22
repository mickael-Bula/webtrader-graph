<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Instrument;
use App\Enum\GapStatus;
use App\Repository\InstrumentRepository;
use App\Repository\QuoteGapRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Liste les séances manquantes, ou en écarte une qu'aucune source ne fournira.
 */
#[AsCommand(name: 'app:quotes:gaps', description: 'Liste les séances manquantes, ou en écarte une')]
final class QuoteGapsCommand extends Command
{
    public function __construct(
        private readonly InstrumentRepository $instrumentRepository,
        private readonly QuoteGapRepository $quoteGapRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('symbol', InputArgument::OPTIONAL, "Symbole d'un seul instrument (ex. LVC.PA) ; obligatoire avec --ignore")
            ->addOption('ignore', null, InputOption::VALUE_REQUIRED, 'Séance manquante à écarter (AAAA-MM-JJ) : elle ne sera plus retentée')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Motif de la séance écartée ; obligatoire avec --ignore');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $instrument = null;
        $symbol = $input->getArgument('symbol');
        if (null !== $symbol) {
            $instrument = $this->instrumentRepository->findOneBy(['symbol' => $symbol]);
            if (null === $instrument) {
                $io->error(sprintf('Aucun instrument avec le symbole « %s ».', $symbol));

                return Command::FAILURE;
            }
        }

        $ignore = $input->getOption('ignore');

        return null === $ignore
            ? $this->list($instrument, $io)
            : $this->ignore($instrument, $ignore, $input->getOption('note'), $io);
    }

    private function list(?Instrument $instrument, SymfonyStyle $io): int
    {
        $gaps = $this->quoteGapRepository->findOpen($instrument);
        if ([] === $gaps) {
            $io->success('Aucune séance manquante.');

            return Command::SUCCESS;
        }

        // PostgreSQL renvoie les dates dans le fuseau de la session (UTC sur le serveur) : elles sont affichées, comme dans
        // les pages (filtre date de Twig), dans le fuseau de PHP
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $rows = [];
        foreach ($gaps as $gap) {
            $rows[] = [
                $gap->getInstrument()?->getSymbol(),
                $gap->getTradingDate()?->format('d/m/Y'),
                $gap->getDetectedAt()->setTimezone($timezone)->format('d/m/Y H:i'),
            ];
        }
        $io->table(['Instrument', 'Séance', 'Détectée le'], $rows);
        $io->writeln(sprintf('%d séance(s) manquante(s), retentée(s) à chaque import.', \count($gaps)));

        return Command::SUCCESS;
    }

    private function ignore(?Instrument $instrument, mixed $date, mixed $note, SymfonyStyle $io): int
    {
        $tradingDate = \is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        if (null === $instrument || false === $tradingDate || $tradingDate->format('Y-m-d') !== $date || !\is_string($note) || '' === trim($note)) {
            $io->error('Pour écarter une séance : app:quotes:gaps SYMBOLE --ignore=AAAA-MM-JJ --note="motif"');

            return Command::INVALID;
        }

        $gap = $this->quoteGapRepository->findOneBy(['instrument' => $instrument, 'tradingDate' => $tradingDate]);
        if (null === $gap || GapStatus::OPEN !== $gap->getStatus()) {
            $io->error(sprintf("Le %s n'est pas une séance manquante de %s.", $tradingDate->format('d/m/Y'), $instrument->getSymbol()));

            return Command::FAILURE;
        }

        $gap->ignore(trim($note), $this->clock->now());
        $this->entityManager->flush();

        $io->success(sprintf('Séance du %s écartée pour %s.', $tradingDate->format('d/m/Y'), $instrument->getSymbol()));

        return Command::SUCCESS;
    }
}
