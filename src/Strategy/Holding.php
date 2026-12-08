<?php

declare(strict_types=1);

namespace App\Strategy;

/**
 * Parts détenues après une suite d'achats et de ventes.
 */
final readonly class Holding
{
    /**
     * @param int        $quantity    Parts détenues
     * @param float|null $pru         Prix de revient d'une part, frais d'achat compris (€) ; null si aucune part n'est détenue
     * @param float      $realizedPnl Plus-values déjà encaissées, frais déduits (€)
     */
    public function __construct(
        public int $quantity,
        public ?float $pru,
        public float $realizedPnl,
    ) {
    }
}
