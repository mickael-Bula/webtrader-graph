<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Schedule;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

final class ScheduleTest extends KernelTestCase
{
    /**
     * Du vendredi 4 au lundi 7 décembre 2026, à l'heure de Paris.
     */
    public function testImporteLesCoursAppliqueLaStrategiePuisCalculeLesSimulationsLesSoirsDeBourse(): void
    {
        $runs = $this->runsBetween('2026-12-04 00:00', '2026-12-08 00:00');

        self::assertSame([
            '04/12 07:15' => 'app:quotes:import',
            '04/12 18:40' => 'app:quotes:import',
            '04/12 18:45' => 'app:strategy:run',
            '04/12 18:50' => 'app:simulation:refresh',
            '04/12 21:40' => 'app:quotes:import',
            '04/12 21:45' => 'app:strategy:run',
            '04/12 21:50' => 'app:simulation:refresh',
            '05/12 07:15' => 'app:quotes:import',
            '07/12 18:40' => 'app:quotes:import',
            '07/12 18:45' => 'app:strategy:run',
            '07/12 18:50' => 'app:simulation:refresh',
            '07/12 21:40' => 'app:quotes:import',
            '07/12 21:45' => 'app:strategy:run',
            '07/12 21:50' => 'app:simulation:refresh',
        ], $runs);
    }

    /**
     * Le processus est arrêté du lundi midi au jeudi 20 h : seul le dernier passage prévu de chaque tâche a lieu au
     * redémarrage.
     */
    public function testRattrapeLeDernierPassageManque(): void
    {
        $cache = new ArrayAdapter(deepClone: false);

        self::assertSame([], $this->startAt('2026-12-07 12:00', $cache));
        self::assertSame(['10/12 07:15 app:quotes:import', '10/12 18:40 app:quotes:import', '10/12 18:45 app:strategy:run', '10/12 18:50 app:simulation:refresh'], $this->startAt('2026-12-10 20:00', $cache));
        self::assertSame([], $this->startAt('2026-12-10 20:01', $cache));
    }

    public function testSuitLHeureDEte(): void
    {
        self::assertArrayHasKey('01/07 18:40', $this->runsBetween('2026-07-01 00:00', '2026-07-02 00:00'));
    }

    public function testLesCommandesPlanifieesExistent(): void
    {
        $application = new Application(self::bootKernel());

        foreach ($this->runsBetween('2026-12-04 00:00', '2026-12-05 00:00') as $command) {
            self::assertTrue($application->has($command), $command);
        }
    }

    /**
     * Démarre un nouveau processus, et retourne les commandes qu'il lance aussitôt.
     *
     * @return list<string>
     */
    private function startAt(string $now, ArrayAdapter $cache): array
    {
        $generator = new MessageGenerator(new Schedule($cache), 'default', new MockClock($now, 'Europe/Paris'));

        $runs = [];
        foreach ($generator->getMessages() as $context => $message) {
            self::assertInstanceOf(RunCommandMessage::class, $message);
            $runs[] = $context->triggeredAt->format('d/m H:i').' '.$message->input;
        }

        return $runs;
    }

    /**
     * @return array<string, string> Commandes indexées par leur heure de lancement
     */
    private function runsBetween(string $start, string $end): array
    {
        $timezone = new \DateTimeZone('Europe/Paris');
        $end = new \DateTimeImmutable($end, $timezone);

        $runs = [];
        foreach ((new Schedule(new ArrayAdapter()))->getSchedule()->getRecurringMessages() as $recurringMessage) {
            $date = (new \DateTimeImmutable($start, $timezone))->setTimezone(new \DateTimeZone('UTC'));
            $trigger = $recurringMessage->getTrigger();
            $context = new MessageContext('default', $recurringMessage->getId(), $trigger, $date);
            $message = [...$recurringMessage->getMessages($context)][0];
            self::assertInstanceOf(RunCommandMessage::class, $message);

            while (null !== ($date = $trigger->getNextRunDate($date)) && $date < $end) {
                $runs[$date->setTimezone($timezone)->format('d/m H:i')] = $message->input;
            }
        }
        ksort($runs);

        return $runs;
    }
}
