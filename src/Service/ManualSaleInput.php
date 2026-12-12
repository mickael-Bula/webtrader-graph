<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Saisie du formulaire « Vendre hors stratégie », avant sa conversion en ManualSale.
 */
final class ManualSaleInput
{
    #[Assert\NotNull(message: 'La date de vente est obligatoire.')]
    #[Assert\LessThanOrEqual('today', message: 'La date de vente ne peut pas être dans le futur.')]
    public ?\DateTimeImmutable $tradeDate = null;

    #[Assert\NotNull(message: 'La quantité est obligatoire.')]
    #[Assert\Positive(message: 'La quantité doit être supérieure à zéro.')]
    public ?int $quantity = null;

    #[Assert\NotNull(message: 'Le prix obtenu est obligatoire.')]
    #[Assert\Positive(message: 'Le prix doit être supérieur à zéro.')]
    public ?float $vehiclePrice = null;

    #[Assert\Positive(message: 'Le cours doit être supérieur à zéro.')]
    public ?float $underlyingPrice = null;

    /** Frais de courtage (€) ; calculés par la grille du courtier si absents */
    #[Assert\PositiveOrZero(message: 'Les frais ne peuvent pas être négatifs.')]
    public ?float $fees = null;

    /**
     * @param float $underlyingPrice Cours du sous-jacent saisi, ou repris des cotations
     */
    public function toSale(float $underlyingPrice): ManualSale
    {
        if (null === $this->tradeDate || null === $this->quantity || null === $this->vehiclePrice) {
            throw new \LogicException('La saisie doit être validée avant sa conversion.');
        }

        return new ManualSale($this->tradeDate, $this->quantity, $this->vehiclePrice, $underlyingPrice, $this->fees);
    }
}
