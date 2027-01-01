<?php

declare(strict_types=1);

namespace App;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Importe les cours, applique la stratégie et calcule les simulations chaque soir de bourse.
 *
 * La séance du jour n'est importée qu'à partir de 18 h 30. Le second passage rattrape un échec de Yahoo lors du premier ; s'il
 * n'y a rien de nouveau, il ne fait rien.
 *
 * L'or, le pétrole et les devises cotent jusque dans la nuit : leur séance n'est définitive que vers 7 h, d'où un import
 * du mardi au samedi matin.
 */
#[AsSchedule]
final readonly class Schedule implements ScheduleProviderInterface
{
    private const TIMEZONE = 'Europe/Paris';

    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            // Si le processus était arrêté à l'heure prévue, le dernier passage manqué a lieu à son redémarrage
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            // add() et non with(), qui renverrait un nouveau planning sans ces réglages
            ->add(
                RecurringMessage::cron('15 7 * * 2-6', new RunCommandMessage('app:quotes:import'), self::TIMEZONE),
                RecurringMessage::cron('40 18,21 * * 1-5', new RunCommandMessage('app:quotes:import'), self::TIMEZONE),
                RecurringMessage::cron('45 18,21 * * 1-5', new RunCommandMessage('app:strategy:run'), self::TIMEZONE),
                // Sans nouvelle séance, les simulations sont déjà en cache : la commande ne fait rien
                RecurringMessage::cron('50 18,21 * * 1-5', new RunCommandMessage('app:simulation:refresh'), self::TIMEZONE),
            );
    }
}
