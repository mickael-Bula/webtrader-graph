<?php

declare(strict_types=1);

namespace App\Command;

use App\Engine\DailyStrategyEngine;
use App\Entity\TradingPlan;
use App\Repository\LogEntryRepository;
use App\Repository\TradingPlanRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:strategy:run', description: 'Applique la stratégie aux séances qui ne sont pas encore traitées')]
final class RunStrategyCommand extends Command
{
    public function __construct(
        private readonly TradingPlanRepository $tradingPlanRepository,
        private readonly LogEntryRepository $logEntryRepository,
        private readonly DailyStrategyEngine $engine,
        private readonly ManagerRegistry $managerRegistry,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $planIds = $this->tradingPlanRepository->findEnabledIds();
        if ([] === $planIds) {
            $io->writeln('Aucun plan actif.');

            return Command::SUCCESS;
        }

        $isSuccessful = true;
        foreach ($planIds as $planId) {
            // Un échec n'empêche pas de traiter les plans suivants
            $isSuccessful = $this->runPlan($planId, $io) && $isSuccessful;
        }

        return $isSuccessful ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return bool Faux si le traitement a échoué
     */
    private function runPlan(int $planId, SymfonyStyle $io): bool
    {
        $plan = $this->tradingPlanRepository->find($planId);
        if (null === $plan) {
            return true;
        }

        $label = sprintf('Plan %d (%s)', $planId, $plan->getVehicle()?->getSymbol());
        $formerDate = $plan->getLastProcessedDate();

        try {
            $dayCount = $this->engine->run($plan);
        } catch (\Exception $e) {
            $io->error(sprintf('%s : %s', $label, $e->getMessage()));

            // Doctrine se ferme après une erreur, et les entités chargées ne sont plus fiables
            $this->managerRegistry->resetManager();

            return false;
        }

        $io->writeln(match ($dayCount) {
            0 => sprintf('%s : aucune nouvelle séance', $label),
            1 => sprintf('%s : 1 séance traitée (%s)', $label, $plan->getLastProcessedDate()?->format('d/m/Y')),
            default => sprintf("%s : %d séances traitées (jusqu'au %s)", $label, $dayCount, $plan->getLastProcessedDate()?->format('d/m/Y')),
        });
        if ($dayCount > 0 && null !== $formerDate) {
            $this->displayJournal($plan, $formerDate, $io);
        }

        // État prévu, qui se résout seul : la commande réussit, mais le signale
        $gap = $this->engine->findBlockingGap($plan);
        if (null !== $gap) {
            $io->warning(sprintf(
                '%s : séances suspendues à partir du %s, cours manquant pour %s. Elles seront traitées dès que ce cours sera connu, ou après « app:quotes:gaps --ignore ».',
                $label,
                $gap->getTradingDate()?->format('d/m/Y'),
                $gap->getInstrument()?->getSymbol(),
            ));
        }

        return true;
    }

    private function displayJournal(TradingPlan $plan, \DateTimeImmutable $formerDate, SymfonyStyle $io): void
    {
        foreach ($this->logEntryRepository->findAfterDate($plan, $formerDate) as $entry) {
            $io->writeln(sprintf('  %s  %s', $entry->getMarketDate()?->format('d/m/Y'), $entry->getMessage()));
        }
    }
}
