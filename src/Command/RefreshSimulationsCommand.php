<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\TradingPlanRepository;
use App\Simulation\CachedSimulations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:simulation:refresh', description: 'Calcule les simulations de la stratégie depuis chaque année, si elles ne sont pas déjà en cache')]
final class RefreshSimulationsCommand extends Command
{
    public function __construct(
        private readonly TradingPlanRepository $tradingPlanRepository,
        private readonly CachedSimulations $cachedSimulations,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, "Recalcule même si les simulations sont en cache, par exemple après la correction d'une cotation");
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
            $isSuccessful = $this->refresh($planId, (bool) $input->getOption('force'), $io) && $isSuccessful;
        }

        return $isSuccessful ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return bool Faux si le calcul a échoué
     */
    private function refresh(int $planId, bool $force, SymfonyStyle $io): bool
    {
        $plan = $this->tradingPlanRepository->find($planId);
        if (null === $plan) {
            return true;
        }

        $label = sprintf('Plan %d', $planId);
        $start = hrtime(true);
        try {
            [$simulations, $isComputed] = $this->cachedSimulations->refresh($plan, $force);
        } catch (\DomainException $e) {
            $io->error(sprintf('%s : %s', $label, $e->getMessage()));

            return false;
        }

        if ([] === $simulations) {
            $io->writeln(sprintf('%s : aucune cotation à simuler', $label));

            return true;
        }

        $years = sprintf('%d à %d', $simulations[0]->year, $simulations[\count($simulations) - 1]->year);
        $io->writeln($isComputed
            ? sprintf('%s : %d simulations calculées (%s), en %s s', $label, \count($simulations), $years, number_format((hrtime(true) - $start) / 1e9, 1, ',', ' '))
            : sprintf('%s : simulations déjà à jour (%s)', $label, $years));

        foreach ($simulations as $simulation) {
            if (null !== $simulation->error) {
                $io->warning(sprintf('Départ %d : %s', $simulation->year, $simulation->error));
            }
        }

        return true;
    }
}
