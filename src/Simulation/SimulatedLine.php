<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Enum\LineStatus;

/**
 * Ligne d'une simulation, tenue en mémoire : équivalent de l'entité Line, réduit à ce dont le moteur a besoin.
 *
 * Les cours sont arrondis à 4 décimales, comme en base. Les propriétés sont publiques et modifiables : l'objet ne sort
 * pas du simulateur.
 */
final class SimulatedLine
{
    public LineStatus $status = LineStatus::WAITING;

    /** Parts détenues : zéro jusqu'à l'achat */
    public int $quantity = 0;

    public ?float $vehicleSellTarget = null;

    /** Prix d'achat réel d'une part (€) */
    public ?float $buyPrice = null;

    /** Date d'achat, ou celle de la ligne d'origine pour un reliquat CORE : elle fixe l'ordre de vente du CORE */
    public ?\DateTimeImmutable $purchaseDate = null;

    /**
     * @param int   $sequence           Ordre de création, qui remplace l'identifiant en base
     * @param int   $rank               Rang dans le cycle (1 pour la première ligne) ; 0 pour un reliquat CORE
     * @param float $underlyingBuyLimit Seuil d'achat sur le sous-jacent
     * @param float $vehicleBuyLimit    Limite de l'ordre d'achat sur le véhicule (€)
     * @param int   $initialQuantity    Parts de l'ordre d'achat
     */
    public function __construct(
        public readonly int $sequence,
        public readonly SimulatedCycle $cycle,
        public readonly int $rank,
        public float $underlyingBuyLimit,
        public float $vehicleBuyLimit,
        public int $initialQuantity,
        public bool $isCore = false,
    ) {
    }
}
