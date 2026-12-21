<?php

declare(strict_types=1);

namespace App\Simulation;

/**
 * Synthèse d'une courbe de valeur : valeur finale, performance et plus forte baisse.
 */
final readonly class SeriesSummary
{
    /** Durée en dessous de laquelle une performance annualisée n'a pas de sens (jours) */
    private const MIN_ANNUALIZED_DAYS = 365;

    /**
     * @param float      $finalValue              Dernière valeur
     * @param float      $totalReturnPercent      Performance de la première à la dernière valeur (%)
     * @param float|null $annualizedReturnPercent Performance ramenée à un an (%) ; null sur moins d'un an
     * @param float      $maxDrawdownPercent      Plus forte baisse depuis un plus haut précédent (%), négative ou nulle
     */
    public function __construct(
        public float $finalValue,
        public float $totalReturnPercent,
        public ?float $annualizedReturnPercent,
        public float $maxDrawdownPercent,
    ) {
    }

    /**
     * @param array<string, float> $values Valeurs par date (Y-m-d), par ordre chronologique ; la première est la valeur de départ
     *
     * @throws \InvalidArgumentException si la courbe est vide ou si une valeur n'est pas positive
     */
    public static function of(array $values): self
    {
        if ([] === $values) {
            throw new \InvalidArgumentException('La courbe ne contient aucune valeur.');
        }

        $peak = 0.0;
        $maxDrawdown = 0.0;
        foreach ($values as $value) {
            if ($value <= 0) {
                throw new \InvalidArgumentException('Les valeurs de la courbe doivent être positives.');
            }
            $peak = max($peak, $value);
            $maxDrawdown = min($maxDrawdown, $value / $peak - 1);
        }

        $first = reset($values);
        $last = end($values);
        $ratio = $last / $first;
        $days = (new \DateTimeImmutable((string) array_key_first($values)))->diff(new \DateTimeImmutable((string) array_key_last($values)))->days;

        return new self(
            finalValue: $last,
            totalReturnPercent: ($ratio - 1) * 100,
            annualizedReturnPercent: $days < self::MIN_ANNUALIZED_DAYS ? null : ($ratio ** (365.25 / $days) - 1) * 100,
            maxDrawdownPercent: $maxDrawdown * 100,
        );
    }
}
