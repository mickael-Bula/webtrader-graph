<?php

declare(strict_types=1);

namespace App\Strategy\Sale;

use App\Enum\Phase;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Choisit la stratégie de vente correspondant à une phase.
 */
final readonly class SalesStrategySelector
{
    /**
     * @param iterable<SalesStrategyInterface> $strategies
     */
    public function __construct(
        #[AutowireIterator(SalesStrategyInterface::class)]
        private iterable $strategies,
    ) {
    }

    /**
     * @throws \LogicException si aucune stratégie, ou plusieurs, correspondent à la phase
     */
    public function select(Phase $phase): SalesStrategyInterface
    {
        $selected = null;
        foreach ($this->strategies as $strategy) {
            if (!$strategy->supports($phase)) {
                continue;
            }

            if (null !== $selected) {
                throw new \LogicException(sprintf('Plusieurs stratégies de vente pour la phase %d.', $phase->value));
            }
            $selected = $strategy;
        }

        return $selected ?? throw new \LogicException(sprintf('Aucune stratégie de vente pour la phase %d.', $phase->value));
    }
}
