<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Entity\Execution;
use App\Enum\SaleCategory;

/**
 * Résultat d'une vente par rapport à l'achat de sa propre ligne, et non au PRU global du plan.
 *
 * Exemple de phase 2 : 40 parts à 20 €, dont 33 vendues à 24 €. Le coût est celui des 40 parts (800 €), la vente rapporte
 * 792 € et laisse 7 parts gratuites : il manque 8 €, plus les frais.
 */
final readonly class SalePerformance
{
    /**
     * @param Execution          $sale         Vente enregistrée
     * @param \DateTimeImmutable $buyDate      Date de l'achat ; pour des parts gratuites, celle de leur ligne d'origine
     * @param \DateTimeImmutable $saleDate     Date de la vente
     * @param int                $quantity     Parts vendues
     * @param float              $buyPrice     Prix d'achat d'une part (€) ; pour des parts gratuites, celui de leur ligne d'origine
     * @param float              $salePrice    Prix de vente d'une part (€)
     * @param float              $cost         Capital à récupérer, hors frais (€) : parts vendues et parts gratuites laissées
     *                                         par la vente ; nul pour des parts gratuites
     * @param float              $purchaseFees Part des frais d'achat qui revient à cette vente (€)
     * @param float              $saleFees     Frais de la vente (€)
     * @param int                $freeShares   Parts gratuites laissées par la vente (phase 2)
     */
    public function __construct(
        public Execution $sale,
        public SaleCategory $category,
        public \DateTimeImmutable $buyDate,
        public \DateTimeImmutable $saleDate,
        public int $quantity,
        public float $buyPrice,
        public float $salePrice,
        public float $cost,
        public float $purchaseFees,
        public float $saleFees,
        public int $freeShares = 0,
    ) {
    }

    public function proceeds(): float
    {
        return $this->quantity * $this->salePrice;
    }

    /**
     * Montant vendu, moins le coût et les frais d'achat et de vente (€). En phase 2, c'est l'écart sur le capital.
     */
    public function gain(): float
    {
        return $this->proceeds() - $this->cost - $this->purchaseFees - $this->saleFees;
    }

    /**
     * Hausse du prix d'une part entre l'achat et la vente, hors frais (%). Elle ne dépend ni de la quantité ni de la phase.
     */
    public function pricePerformance(): float
    {
        return ($this->salePrice / $this->buyPrice - 1) * 100;
    }

    /**
     * Jours de calendrier entre l'achat et la vente.
     */
    public function holdingDays(): int
    {
        return (int) $this->buyDate->diff($this->saleDate)->format('%r%a');
    }

    /**
     * Valeur des parts gratuites laissées par la vente, au prix de vente (€).
     */
    public function freeSharesValue(): float
    {
        return $this->freeShares * $this->salePrice;
    }

    /**
     * Une vente de phase 2 est gagnante si elle laisse au moins une part gratuite et récupère le capital à moins d'une
     * part près, hors frais : les parts étant entières, il manque souvent quelques euros. Les autres ventes sont
     * gagnantes si leur gain est positif, frais compris.
     */
    public function isWinning(): bool
    {
        if (SaleCategory::CAPITAL_RECOVERY === $this->category) {
            return $this->freeShares >= 1 && $this->cost - $this->proceeds() < $this->salePrice;
        }

        // L'arrondi évite qu'une imprécision de calcul fasse passer une vente blanche pour un gain
        return round($this->gain(), 2) > 0;
    }
}
