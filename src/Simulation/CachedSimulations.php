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
 * La clé (version()) dépend des réglages, de l'empreinte des cours du LVC et du CAC, et de la version du calcul : une
 * nouvelle séance, une séance passée comblée ou corrigée la changent. Seul un cours corrigé à la main en SQL, sans mise à
 * jour de sa date d'import, demande de recalculer avec refresh(), avec $force.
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
     * Version des simulations du plan : elle change avec les réglages, les cours et le calcul. Peu coûteuse, elle ne lance
     * aucune simulation : la page s'en sert pour que le navigateur garde les simulations d'une même version.
     *
     * @return string|null Null tant qu'il n'y a aucune cotation
     *
     * @throws \DomainException si le LVC n'existe pas
     */
    public function version(TradingPlan $plan): ?string
    {
        $fingerprint = $this->runner->quotesFingerprint();

        return null === $fingerprint ? null : $this->versionOf($this->runner->parameters($plan), $fingerprint);
    }

    /**
     * @return array{list<YearSimulation>, bool}
     */
    private function fetch(TradingPlan $plan, bool $force): array
    {
        $parameters = $this->runner->parameters($plan);
        $fingerprint = $this->runner->quotesFingerprint();
        if (null === $fingerprint) {
            return [[], false];
        }

        $isComputed = false;
        $simulations = $this->cacheSimulations->get(
            'simulations_'.$this->versionOf($parameters, $fingerprint),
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

    private function versionOf(SimulationParameters $parameters, string $quotesFingerprint): string
    {
        return hash('xxh128', serialize([self::VERSION, $parameters, $quotesFingerprint]));
    }
}
