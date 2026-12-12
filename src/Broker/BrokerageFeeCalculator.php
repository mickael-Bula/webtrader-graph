<?php

declare(strict_types=1);

namespace App\Broker;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Calcule les frais de courtage d'un ordre, selon la grille tarifaire du courtier.
 */
final readonly class BrokerageFeeCalculator
{
    /**
     * @param list<array{up_to?: int|float, fixed?: int|float, percent?: int|float}> $grid Tranches par montant croissant :
     *                                                                                     borne incluse (€), absente de la
     *                                                                                     dernière, et montant fixe (€) ou
     *                                                                                     pourcentage de l'ordre
     *
     * @throws \InvalidArgumentException si la grille est incohérente
     */
    public function __construct(
        #[Autowire(param: 'app.brokerage_fees')]
        private array $grid,
    ) {
        $formerLimit = 0.0;
        $lastIndex = count($grid) - 1;
        if ($lastIndex < 0) {
            throw new \InvalidArgumentException('La grille des frais est vide.');
        }

        foreach ($grid as $index => $bracket) {
            if (isset($bracket['fixed']) === isset($bracket['percent'])) {
                throw new \InvalidArgumentException('Une tranche de frais a soit un montant fixe, soit un pourcentage.');
            }
            if (($bracket['fixed'] ?? $bracket['percent'] ?? 0) < 0) {
                throw new \InvalidArgumentException('Les frais ne peuvent pas être négatifs.');
            }
            if (isset($bracket['up_to']) === ($index === $lastIndex)) {
                throw new \InvalidArgumentException('Toutes les tranches de frais ont une borne, sauf la dernière.');
            }
            if (isset($bracket['up_to']) && $bracket['up_to'] <= $formerLimit) {
                throw new \InvalidArgumentException('Les bornes des tranches de frais doivent être croissantes.');
            }
            $formerLimit = (float) ($bracket['up_to'] ?? $formerLimit);
        }
    }

    /**
     * Exemple avec 39 parts à 19,36 € : 755,04 €, dans la tranche de 500 à 1 000 €, soit 1,90 €.
     *
     * @param float $amount Montant de l'ordre, quantité × prix (€)
     *
     * @return float Frais arrondis au centime (€)
     */
    public function calculate(float $amount): float
    {
        // L'arrondi évite qu'une imprécision de calcul fasse dépasser une borne exactement atteinte
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException("Le montant de l'ordre doit être supérieur à zéro.");
        }

        foreach ($this->grid as $bracket) {
            if (!isset($bracket['up_to']) || $amount <= $bracket['up_to']) {
                return round($bracket['fixed'] ?? $amount * ($bracket['percent'] ?? 0) / 100, 2);
            }
        }

        throw new \LogicException('La dernière tranche de frais doit être sans borne.');
    }
}
