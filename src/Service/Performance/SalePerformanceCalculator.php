<?php

declare(strict_types=1);

namespace App\Service\Performance;

use App\Entity\Execution;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\ExecutionSide;
use App\Enum\LogOrigin;
use App\Enum\SaleCategory;
use App\Repository\ExecutionRepository;
use App\Repository\LineRepository;

/**
 * Compare chaque vente d'un plan à l'achat de sa ligne. Rien n'est stocké : une correction de prix s'y répercute.
 *
 * La somme des gains ne rejoint la plus-value fiscale, calculée au PRU global, qu'une fois toutes les parts vendues.
 */
final readonly class SalePerformanceCalculator
{
    public function __construct(
        private ExecutionRepository $executionRepository,
        private LineRepository $lineRepository,
    ) {
    }

    /**
     * @return list<SalePerformance> Des ventes les plus récentes aux plus anciennes
     */
    public function calculate(TradingPlan $plan): array
    {
        $freeShares = [];
        foreach ($this->lineRepository->findRemainders($plan) as $remainder) {
            $freeShares[(int) $remainder->getParentLine()?->getId()] = $remainder->getInitialQuantity();
        }

        return array_map(
            fn (Execution $sale): SalePerformance => $this->performance($sale, $freeShares[(int) $sale->getLine()?->getId()] ?? 0),
            $this->executionRepository->findSales($plan),
        );
    }

    /**
     * @param int $lineFreeShares Parts gratuites laissées par la ligne, 0 si elle n'en a pas laissé
     */
    private function performance(Execution $sale, int $lineFreeShares): SalePerformance
    {
        $line = $sale->getLine() ?? throw new \LogicException('La vente doit appartenir à une ligne.');
        $purchase = $this->purchase($line->getParentLine() ?? $line);
        $category = $this->category($sale, $line, $lineFreeShares);
        $freeShares = SaleCategory::CAPITAL_RECOVERY === $category ? $lineFreeShares : 0;

        $quantity = (int) $sale->getQuantity();
        $buyPrice = (float) $purchase->getPrice();
        // Les parts gratuites ont déjà été payées par la vente de phase 2, frais d'achat compris
        $paidShares = SaleCategory::REMAINDER === $category ? 0 : $quantity + $freeShares;

        return new SalePerformance(
            sale: $sale,
            category: $category,
            buyDate: $purchase->getTradeDate() ?? throw new \LogicException("La date d'achat est obligatoire."),
            saleDate: $sale->getTradeDate() ?? throw new \LogicException('La date de vente est obligatoire.'),
            quantity: $quantity,
            buyPrice: $buyPrice,
            salePrice: (float) $sale->getPrice(),
            cost: $paidShares * $buyPrice,
            purchaseFees: (float) $purchase->getFees() * $paidShares / (int) $purchase->getQuantity(),
            saleFees: (float) $sale->getFees(),
            freeShares: $freeShares,
        );
    }

    /**
     * Seule la vente du moteur laisse des parts gratuites : une vente partielle faite à la main sur la même ligne reste
     * une vente de trading.
     */
    private function category(Execution $sale, Line $line, int $lineFreeShares): SaleCategory
    {
        return match (true) {
            null !== $line->getParentLine() => SaleCategory::REMAINDER,
            $line->isCore() => SaleCategory::CORE,
            $lineFreeShares > 0 && LogOrigin::WORKFLOW === $sale->getOrigin() => SaleCategory::CAPITAL_RECOVERY,
            default => SaleCategory::TRADING,
        };
    }

    private function purchase(Line $line): Execution
    {
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide()) {
                return $execution;
            }
        }

        throw new \LogicException(sprintf("L'achat de la ligne %d est introuvable.", $line->getId()));
    }
}
