<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Entity\TradingPlan;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Simulations d'un plan, calculées une fois par jour de cotation : une page n'attend le calcul (quelques secondes) que si
 * personne ne l'a lancé depuis le dernier import.
 *
 * La clé dépend des réglages, de la date de la dernière cotation et de la version du calcul. Une cotation corrigée sans
 * nouvelle séance ne change pas la clé : recalculer alors avec refresh().
 */
final readonly class CachedSimulations
{
    /** À augmenter quand le résultat d'une simulation change pour les mêmes cours et les mêmes réglages */
    private const VERSION = 1;

    /** Les entrées périmées (anciennes dates ou anciens réglages) disparaissent d'elles-mêmes (secondes) */
    private const LIFETIME = 7 * 86_400;

    /**
     * @param CacheInterface $cacheSimulations Pool cache.simulations, que Symfony injecte d'après le nom de l'argument
     */
    public function __construct(
        private SimulationRunner $runner,
        private CacheInterface $cacheSimulations,
    ) {
    }

    /**
     * @return list<YearSimulation>
     *
     * @throws \DomainException si le LVC n'existe pas
     */
    public function get(TradingPlan $plan): array
    {
        return $this->fetch($plan, false)[0];
    }

    /**
     * Calcule les simulations si elles ne sont pas en cache, ou toujours avec $force.
     *
     * @return array{list<YearSimulation>, bool} Simulations, et vrai si elles viennent d'être calculées
     *
     * @throws \DomainException si le LVC n'existe pas
     */
    public function refresh(TradingPlan $plan, bool $force = false): array
    {
        return $this->fetch($plan, $force);
    }

    /**
     * @return array{list<YearSimulation>, bool}
     */
    private function fetch(TradingPlan $plan, bool $force): array
    {
        $parameters = $this->runner->parameters($plan);
        $lastDate = $this->runner->lastMarketDate();
        if (null === $lastDate) {
            return [[], false];
        }

        $isComputed = false;
        $simulations = $this->cacheSimulations->get(
            $this->key($parameters, $lastDate),
            function (ItemInterface $item) use ($parameters, &$isComputed): array {
                $item->expiresAfter(self::LIFETIME);
                $isComputed = true;

                return $this->runner->run($parameters);
            },
            $force ? \INF : null,
        );

        return [self::simulations($simulations), $isComputed];
    }

    /**
     * @return list<YearSimulation>
     *
     * @throws \UnexpectedValueException si le cache contient autre chose que des simulations
     */
    private static function simulations(mixed $cached): array
    {
        if (!\is_array($cached) || !array_is_list($cached)) {
            throw new \UnexpectedValueException('Le cache des simulations ne contient pas une liste.');
        }

        foreach ($cached as $simulation) {
            if (!$simulation instanceof YearSimulation) {
                throw new \UnexpectedValueException('Le cache des simulations contient autre chose que des simulations.');
            }
        }

        return $cached;
    }

    private function key(SimulationParameters $parameters, \DateTimeImmutable $lastDate): string
    {
        return 'simulations_'.hash('xxh128', serialize([self::VERSION, $parameters, $lastDate->format('Y-m-d')]));
    }
}
