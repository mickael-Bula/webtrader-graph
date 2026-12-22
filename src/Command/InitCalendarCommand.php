<?php

declare(strict_types=1);

namespace App\Command;

use App\MarketData\EuronextCalendar;
use App\Repository\MarketHolidayRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Enregistre les jours fériés d'Euronext Paris. Ceux qui existent déjà ne sont pas modifiés.
 */
#[AsCommand(name: 'app:calendar:init', description: "Enregistre les jours fériés d'Euronext Paris")]
final class InitCalendarCommand extends Command
{
    /** Année de début de l'historique des cotations */
    private const FIRST_YEAR = 2015;

    public function __construct(
        private readonly EuronextCalendar $calendar,
        private readonly MarketHolidayRepository $marketHolidayRepository,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Première année (AAAA)', (string) self::FIRST_YEAR)
            ->addOption('to', null, InputOption::VALUE_REQUIRED, "Dernière année (AAAA) ; par défaut, l'année prochaine");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $from = $this->parseYear($input->getOption('from'));
        $toOption = $input->getOption('to');
        $to = null === $toOption ? (int) $this->clock->now()->format('Y') + 1 : $this->parseYear($toOption);
        if (null === $from || null === $to || $from > $to) {
            $io->error('Les années doivent être au format AAAA, la première avant la dernière.');

            return Command::INVALID;
        }

        $holidays = [];
        for ($year = $from; $year <= $to; ++$year) {
            $holidays += $this->calendar->holidays($year);
        }

        $count = $this->marketHolidayRepository->insertMissing(EuronextCalendar::EXCHANGE, $holidays);

        $io->success(sprintf('%d jour(s) férié(s) ajouté(s) de %d à %d, %d déjà présent(s).', $count, $from, $to, \count($holidays) - $count));

        return Command::SUCCESS;
    }

    private function parseYear(mixed $value): ?int
    {
        return \is_string($value) && 1 === preg_match('/^\d{4}$/', $value) ? (int) $value : null;
    }
}
