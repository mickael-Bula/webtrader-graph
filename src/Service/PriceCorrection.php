<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Effet de la correction d'un prix d'achat ou de vente et de ses frais, pour en informer l'utilisateur.
 */
final readonly class PriceCorrection
{
    /**
     * @param float      $formerPrice     Prix enregistré avant la correction
     * @param float      $price           Prix payé ou obtenu chez le courtier
     * @param float|null $formerTarget    Cible de revente avant la correction ; null sans cible (CORE, vente)
     * @param float|null $target          Cible de revente après la correction ; null sans cible (CORE, vente)
     * @param bool       $isTargetReached Vrai si la nouvelle cible est déjà atteinte par le dernier cours : le moteur
     *                                    peut vendre dès la prochaine séance
     * @param float      $formerFees      Frais enregistrés avant la correction (€)
     * @param float      $fees            Frais après la correction (€)
     * @param bool       $isSale          Vrai pour une vente, faux pour un achat
     */
    public function __construct(
        public float $formerPrice,
        public float $price,
        public ?float $formerTarget,
        public ?float $target,
        public bool $isTargetReached,
        public float $formerFees = 0.0,
        public float $fees = 0.0,
        public bool $isSale = false,
    ) {
    }

    /**
     * Si la cible change, l'ordre de vente est à modifier chez le courtier.
     */
    public function isTargetChanged(): bool
    {
        return $this->formerTarget !== $this->target;
    }

    public function isPriceChanged(): bool
    {
        return $this->formerPrice !== $this->price;
    }

    public function areFeesChanged(): bool
    {
        return $this->formerFees !== $this->fees;
    }

    public function title(): string
    {
        $trade = $this->isSale ? 'de vente' : "d'achat";

        return $this->isPriceChanged() ? "Prix $trade corrigé" : "Frais $trade corrigés";
    }

    /**
     * Par exemple « 19,36 € → 19,31 € », « 19,36 € → 19,31 €, frais 1,90 € → 2,50 € », ou « 1,90 € → 2,50 € » pour les
     * frais seuls.
     */
    public function change(): string
    {
        $price = $this->format($this->formerPrice).' → '.$this->format($this->price);
        $fees = $this->format($this->formerFees).' → '.$this->format($this->fees);
        if (!$this->isPriceChanged()) {
            return $fees;
        }

        return $this->areFeesChanged() ? $price.', frais '.$fees : $price;
    }

    /**
     * Par exemple « 23,23 € → 23,17 € ».
     */
    public function targetChange(): string
    {
        return $this->format((float) $this->formerTarget).' → '.$this->format((float) $this->target);
    }

    /**
     * Deux à quatre décimales : un prix d'exécution peut être de 42,925 €.
     */
    private function format(float $value): string
    {
        $decimals = strlen(rtrim(substr(number_format($value, 4, '.', ''), -4), '0'));

        return number_format($value, max(2, $decimals), ',', ' ').' €';
    }
}
