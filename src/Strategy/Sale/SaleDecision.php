<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

/**
 * Parts à vendre quand une ligne atteint sa cible de revente.
 */
final readonly class SaleDecision
{
    /**
     * @param int $soldQuantity     Parts de la ligne à vendre
     * @param int $keptQuantity     Parts de la ligne à conserver, dans une nouvelle ligne CORE
     * @param int $soldCoreQuantity Parts CORE à vendre en plus, en commençant par les plus anciennes
     */
    private function __construct(
        public int $soldQuantity,
        public int $keptQuantity,
        public int $soldCoreQuantity,
    ) {
    }

    /**
     * La ligne est conservée telle quelle.
     */
    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    /**
     * Toute la ligne est vendue, avec éventuellement des parts CORE.
     */
    public static function total(SaleContext $context, int $soldCoreQuantity = 0): self
    {
        if ($soldCoreQuantity < 0 || $soldCoreQuantity > $context->coreQuantity) {
            throw new \InvalidArgumentException(sprintf('Vente de %d parts CORE impossible : le plan en détient %d.', $soldCoreQuantity, $context->coreQuantity));
        }

        return new self($context->quantity, 0, $soldCoreQuantity);
    }

    /**
     * Une partie de la ligne est vendue, le reste devient une ligne CORE.
     */
    public static function partial(SaleContext $context, int $soldQuantity): self
    {
        if ($soldQuantity <= 0 || $soldQuantity >= $context->quantity) {
            throw new \InvalidArgumentException(sprintf('Vente partielle de %d parts impossible : la ligne en détient %d.', $soldQuantity, $context->quantity));
        }

        return new self($soldQuantity, $context->quantity - $soldQuantity, 0);
    }

    public function isSale(): bool
    {
        return $this->soldQuantity > 0;
    }
}
