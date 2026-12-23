<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

/**
 * Ligne de la card « Stratégie active » : un niveau du véhicule, son écart avec le dernier cours et le seuil du sous-jacent.
 */
final readonly class StrategyRow
{
    /**
     * @param string                  $label           « Achat R2 », « Cible R1 »…
     * @param float|null              $level           Limite d'achat ou cible de vente sur le véhicule (€) ; null si non calculée
     * @param float|null              $gapPercent      Écart avec le dernier cours du véhicule, en % de ce cours ; positif tant que le niveau n'est pas atteint
     * @param float|null              $underlyingLevel Seuil correspondant sur le sous-jacent (points), à titre d'information
     * @param float|null              $buyPrice        Prix d'achat de la position ; null pour un ordre en attente
     * @param \DateTimeImmutable|null $buyDate         Séance d'achat de la position ; null pour un ordre en attente
     * @param ExpectedSale|null       $expectedSale    Parts à revendre à la cible ; null pour un ordre en attente ou une ligne sans cible
     */
    public function __construct(
        public string $label,
        public ?float $level,
        public ?float $gapPercent,
        public ?float $underlyingLevel,
        public ?float $buyPrice = null,
        public ?\DateTimeImmutable $buyDate = null,
        public ?ExpectedSale $expectedSale = null,
    ) {
    }

    public function isReached(): bool
    {
        return null !== $this->gapPercent && $this->gapPercent <= 0;
    }
}
