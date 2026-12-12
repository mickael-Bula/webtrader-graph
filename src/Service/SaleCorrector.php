<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Execution;
use App\Entity\TradingPlan;
use App\Enum\ExecutionSide;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\ExecutionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Remplace le prix d'une vente enregistrée par celui obtenu chez le courtier, hors frais, et corrige ses frais.
 *
 * Les espèces et la plus-value changent ; le PRU, la phase et les quantités vendues ou conservées ne changent pas.
 */
final readonly class SaleCorrector
{
    public function __construct(
        private ExecutionRepository $executionRepository,
        private PlanValuator $planValuator,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ventes passées par le même ordre chez le courtier : un ordre de CORE peut vendre les parts de plusieurs lignes.
     *
     * @return non-empty-list<Execution>
     */
    public function findOrder(Execution $sale): array
    {
        $sales = $this->executionRepository->findSameOrder($sale);

        return [] === $sales ? [$sale] : $sales;
    }

    /**
     * Frais de l'ordre entier (€).
     *
     * @param list<Execution> $order
     */
    public function orderFees(array $order): float
    {
        return round(array_sum(array_map(static fn (Execution $sale): float => (float) $sale->getFees(), $order)), 2);
    }

    /**
     * Nombre de parts vendues par l'ordre entier.
     *
     * @param list<Execution> $order
     */
    public function orderQuantity(array $order): int
    {
        return array_sum(array_map(static fn (Execution $sale): int => (int) $sale->getQuantity(), $order));
    }

    /**
     * Corrige toutes les ventes de l'ordre.
     *
     * @param float|null $fees Frais de l'ordre entier (€), répartis selon les parts vendues ; inchangés si absents
     *
     * @throws \DomainException si la saisie est incohérente ou si les espèces ne suffisent pas
     */
    public function correct(Execution $sale, float $price, ?float $fees = null): PriceCorrection
    {
        if (ExecutionSide::SELL !== $sale->getSide()) {
            throw new \LogicException('Seule une vente peut être corrigée ici.');
        }
        $plan = $sale->getLine()?->getCycle()?->getTradingPlan() ?? throw new \LogicException('La vente doit appartenir à un plan.');
        $order = $this->findOrder($sale);
        $quantity = $this->orderQuantity($order);

        // Le prix est enregistré avec quatre décimales : tout est calculé à partir de cette valeur
        $price = round($price, 4);
        if ($price <= 0) {
            throw new \DomainException('Le prix doit être supérieur à zéro.');
        }
        if (null !== $fees && $fees < 0) {
            throw new \DomainException('Les frais ne peuvent pas être négatifs.');
        }
        $formerFees = $this->orderFees($order);
        $fees = null === $fees ? $formerFees : round($fees, 2);
        $correction = new PriceCorrection((float) $sale->getPrice(), $price, null, null, false, $formerFees, $fees, isSale: true);
        if (!$correction->isPriceChanged() && !$correction->areFeesChanged()) {
            throw new \DomainException('Ce prix et ces frais sont déjà ceux qui sont enregistrés.');
        }
        $this->denyOverdraft($plan, $quantity * ($correction->formerPrice - $price) + $fees - $formerFees);

        if ($correction->areFeesChanged()) {
            $this->splitFees($order, $quantity, $fees);
        }
        foreach ($order as $execution) {
            $execution->setPrice(number_format($price, 4, '.', ''));
            $this->updateRealizedPnl($execution);
        }

        $message = sprintf(
            '%s : %d %s%s du %s, %s',
            $correction->title(),
            $quantity,
            $plan->getVehicle()?->getSymbol(),
            $sale->getLine()->isCore() ? ' du CORE' : '',
            $sale->getTradeDate()?->format('d/m/Y'),
            $correction->change(),
        );
        $this->tradeLogger->log(LogAction::SELL, $message, $sale->getLine(), LogContext::CLOSED, $this->today(), [
            'formerPrice' => number_format($correction->formerPrice, 4, '.', ''),
            'price' => $sale->getPrice(),
            'formerFees' => number_format($formerFees, 2, '.', ''),
            'fees' => number_format($fees, 2, '.', ''),
            'correctedSales' => count($order),
        ], LogOrigin::USER);

        $this->entityManager->flush();

        return $correction;
    }

    /**
     * Le total réparti est arrondi à chaque ligne : la somme des parts est égale aux frais de l'ordre, au centime près.
     *
     * @param list<Execution> $order
     */
    private function splitFees(array $order, int $orderQuantity, float $fees): void
    {
        $quantity = 0;
        $allocated = 0.0;
        foreach ($order as $execution) {
            $quantity += (int) $execution->getQuantity();
            $total = round($fees * $quantity / $orderQuantity, 2);
            $execution->setFees(number_format($total - $allocated, 2, '.', ''));
            $allocated = $total;
        }
    }

    private function updateRealizedPnl(Execution $execution): void
    {
        $pru = $execution->getPruBefore() ?? throw new \LogicException('Le PRU avant la vente est obligatoire.');
        $realizedPnl = (int) $execution->getQuantity() * ((float) $execution->getPrice() - (float) $pru) - (float) $execution->getFees();
        $execution->setRealizedPnl(number_format($realizedPnl, 2, '.', ''));
    }

    /**
     * Un prix plus haut est toujours accepté : il apporte des espèces.
     */
    private function denyOverdraft(TradingPlan $plan, float $lostCash): void
    {
        $portfolio = $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');
        $cash = $this->planValuator->cash($portfolio, $this->today());
        if ($lostCash > 0 && round($cash - $lostCash, 2) < 0) {
            throw new \DomainException(sprintf('Espèces insuffisantes : %s € disponibles, et cette correction en retire %s €.', $this->format($cash), $this->format($lostCash)));
        }
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0);
    }

    private function format(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}
