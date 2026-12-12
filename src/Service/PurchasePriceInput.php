<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Saisie du formulaire « Corriger le prix d'achat ».
 */
final class PurchasePriceInput
{
    #[Assert\NotNull(message: 'Le prix payé est obligatoire.')]
    #[Assert\Positive(message: 'Le prix doit être supérieur à zéro.')]
    public ?float $price = null;

    /** Frais de courtage (€) ; inchangés si absents */
    #[Assert\PositiveOrZero(message: 'Les frais ne peuvent pas être négatifs.')]
    public ?float $fees = null;

    public function toPrice(): float
    {
        return $this->price ?? throw new \LogicException('La saisie doit être validée avant sa conversion.');
    }
}
