<?php

declare(strict_types=1);

namespace App\Strategy;

/**
 * Le seuil d'achat est trop loin sous le cours du sous-jacent pour être converti en limite sur le véhicule.
 */
final class ThresholdTooFarException extends \DomainException
{
}
