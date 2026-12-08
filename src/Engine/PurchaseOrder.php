<?php

declare(strict_types=1);

namespace App\Engine;

/**
 * Ordre d'achat d'une ligne, tel qu'il doit être saisi chez le courtier.
 */
final readonly class PurchaseOrder
{
    /**
     * @param string $limit    Limite sur le véhicule (€), à 4 décimales comme en base
     * @param int    $quantity Nombre de parts
     */
    public function __construct(
        public string $limit,
        public int $quantity,
    ) {
    }
}
