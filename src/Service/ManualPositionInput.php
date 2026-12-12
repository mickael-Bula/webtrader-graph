<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Cycle;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Saisie du formulaire « Ajouter une position », avant sa conversion en ManualPosition.
 */
final class ManualPositionInput
{
    public const CORE = 'core';
    public const TRADING = 'trading';

    #[Assert\NotNull(message: "La date d'achat est obligatoire.")]
    #[Assert\LessThanOrEqual('today', message: "La date d'achat ne peut pas être dans le futur.")]
    public ?\DateTimeImmutable $tradeDate = null;

    #[Assert\NotNull(message: 'La quantité est obligatoire.')]
    #[Assert\Positive(message: 'La quantité doit être supérieure à zéro.')]
    public ?int $quantity = null;

    #[Assert\NotNull(message: 'Le prix payé est obligatoire.')]
    #[Assert\Positive(message: 'Le prix doit être supérieur à zéro.')]
    public ?float $vehiclePrice = null;

    #[Assert\NotNull(message: 'Choisissez CORE ou trading.')]
    #[Assert\Choice(choices: [self::CORE, self::TRADING])]
    public ?string $type = null;

    #[Assert\Positive(message: 'La cible doit être supérieure à zéro.')]
    public ?float $vehicleSellTarget = null;

    #[Assert\Positive(message: 'Le cours doit être supérieur à zéro.')]
    public ?float $underlyingPrice = null;

    /** Cycle manuel en cours à rejoindre ; un nouveau cycle si absent */
    public ?Cycle $cycle = null;

    #[Assert\Positive(message: 'Le rang doit être supérieur à zéro.')]
    public ?int $rank = null;

    /** Frais de courtage (€) ; calculés par la grille du courtier si absents */
    #[Assert\PositiveOrZero(message: 'Les frais ne peuvent pas être négatifs.')]
    public ?float $fees = null;

    #[Assert\Callback]
    public function validateSellTarget(ExecutionContextInterface $context): void
    {
        if (self::CORE === $this->type && null !== $this->vehicleSellTarget) {
            $context->buildViolation("Une position CORE n'a pas de cible de revente.")
                ->atPath('vehicleSellTarget')
                ->addViolation();
        }
        if (self::CORE === $this->type && null !== $this->cycle) {
            $context->buildViolation('Une position CORE a son propre cycle.')
                ->atPath('cycle')
                ->addViolation();
        }
        if (self::CORE === $this->type && null !== $this->rank) {
            $context->buildViolation("Une position CORE n'a pas de rang.")
                ->atPath('rank')
                ->addViolation();
        }
    }

    /**
     * @param float $underlyingPrice Cours du sous-jacent saisi, ou repris des cotations
     */
    public function toPosition(float $underlyingPrice): ManualPosition
    {
        if (null === $this->tradeDate || null === $this->quantity || null === $this->vehiclePrice || null === $this->type) {
            throw new \LogicException('La saisie doit être validée avant sa conversion.');
        }

        return new ManualPosition(
            $this->tradeDate,
            $this->quantity,
            $this->vehiclePrice,
            $underlyingPrice,
            self::CORE === $this->type,
            $this->vehicleSellTarget,
            $this->cycle,
            $this->rank,
            $this->fees,
        );
    }
}
