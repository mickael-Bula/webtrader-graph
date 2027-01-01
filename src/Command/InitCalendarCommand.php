<?php

declare(strict_types=1);

namespace App\Command;

use App\MarketData\EuronextCalendar;
use App\MarketData\FrankfurtCalendar;
use App\Repository\MarketHolidayRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Enregistre les jours fériés d'Euronext Paris et de Francfort. Ceux qui existent déjà ne sont pas modifiés.
 */
#[AsCommand(name: 'app:calendar:init', description: "Enregistre les jours fériés d'Euronext Paris et de Francfort")]
final class InitCalendarCommand extends Command
{
    /** Année de début de l'historique des cotations */
    private const FIRST_YEAR = 2015;

    public function __construct(
        private readonly EuronextCalendar $euronextCalendar,
        private readonly FrankfurtCalendar $frankfurtCalendar,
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

        $parisHolidays = [];
        $frankfurtHolidays = [];
        for ($year = $from; $year <= $to; ++$year) {
            $parisHolidays += $this->euronextCalendar->holidays($year);
            $frankfurtHolidays += $this->frankfurtCalendar->holidays($year);
        }

        $io->success([
            $this->save('Paris', EuronextCalendar::EXCHANGE, $parisHolidays, $from, $to),
            $this->save('Francfort', FrankfurtCalendar::EXCHANGE, $frankfurtHolidays, $from, $to),
        ]);

        return Command::SUCCESS;
    }

    /**
     * @param array<string, string> $holidays Libellé de chaque férié, indexé par date (AAAA-MM-JJ)
     *
     * @return string Bilan à afficher
     */
    private function save(string $city, string $exchange, array $holidays, int $from, int $to): string
    {
        $count = $this->marketHolidayRepository->insertMissing($exchange, $holidays);

        return sprintf('%s : %d jour(s) férié(s) ajouté(s) de %d à %d, %d déjà présent(s).', $city, $count, $from, $to, \count($holidays) - $count);
    }

    private function parseYear(mixed $value): ?int
    {
        return \is_string($value) && 1 === preg_match('/^\d{4}$/', $value) ? (int) $value : null;
    }
}
