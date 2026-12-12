<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Répartit les frais d'un ordre entre les lignes qu'il concerne, selon les parts de chacune.
 *
 * Le cumul des frais est arrondi au centime, puis on retranche ce qui est déjà réparti : aucune part n'est négative et
 * leur somme est égale aux frais de l'ordre, au centime près.
 */
final readonly class FeeSplitter
{
    /**
     * @param float     $fees       Frais de l'ordre entier (€)
     * @param list<int> $quantities Parts de chaque ligne, dans l'ordre de répartition ; leur somme est celle de l'ordre
     *
     * @return list<float> Frais de chaque ligne (€), dans le même ordre
     */
    public function split(float $fees, array $quantities): array
    {
        $orderQuantity = array_sum($quantities);
        if ($orderQuantity <= 0) {
            throw new \InvalidArgumentException("L'ordre doit porter sur au moins une part.");
        }
        if ($fees < 0) {
            throw new \InvalidArgumentException('Les frais ne peuvent pas être négatifs.');
        }

        $shares = [];
        $quantity = 0;
        $allocated = 0.0;
        foreach ($quantities as $lineQuantity) {
            $quantity += $lineQuantity;
            $total = round($fees * $quantity / $orderQuantity, 2);
            $shares[] = round($total - $allocated, 2);
            $allocated = $total;
        }

        return $shares;
    }
}
