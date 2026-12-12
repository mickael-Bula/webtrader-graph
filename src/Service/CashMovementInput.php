<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\CashMovementType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Saisie du formulaire « Apport / retrait ».
 */
final class CashMovementInput
{
    #[Assert\NotNull(message: 'Choisissez apport ou retrait.')]
    public ?CashMovementType $type = null;

    #[Assert\NotNull(message: 'Le montant est obligatoire.')]
    #[Assert\Positive(message: 'Le montant doit être supérieur à zéro.')]
    public ?float $amount = null;

    #[Assert\NotNull(message: 'La date est obligatoire.')]
    #[Assert\LessThanOrEqual('today', message: 'La date ne peut pas être dans le futur.')]
    public ?\DateTimeImmutable $valueDate = null;

    #[Assert\Length(max: 255, maxMessage: 'Le commentaire ne doit pas dépasser {{ limit }} caractères.')]
    public ?string $comment = null;
}
