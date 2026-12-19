<?php

declare(strict_types=1);

namespace App\Service;

use App\Broker\BrokerageFeeCalculator;
use App\Engine\PendingCoreRefresher;
use App\Engine\PendingOrderRemover;
use App\Engine\SaleRecorder;
use App\Entity\Cycle;
use App\Entity\Execution;
use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Enum\ExecutionSide;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Strategy\SellTargetCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Actions saisies à la main, hors du moteur : positions déjà achetées, ordres retirés, ventes hors stratégie,
 * prix d'achat corrigés.
 */
final readonly class ManualTrade
{
    public function __construct(
        private PlanValuator $planValuator,
        private SellTargetCalculator $sellTargetCalculator,
        private QuoteRepository $quoteRepository,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private PendingOrderRemover $pendingOrderRemover,
        private SaleRecorder $saleRecorder,
        private LineRepository $lineRepository,
        private SaleRecalculator $saleRecalculator,
        private BrokerageFeeCalculator $feeCalculator,
        private PendingCoreRefresher $pendingCoreRefresher,
    ) {
    }

    /**
     * Enregistre une position déjà achetée chez le courtier, dans un cycle manuel.
     *
     * Le cycle n'est jamais actif : il ne déplace pas la grille du moteur. Une position CORE n'ayant rien à vendre
     * avant la phase 4, elle a son propre cycle, clôturé dès sa création, comme un cycle du moteur qui ne garde que du
     * CORE. Une position de trading crée un cycle en cours, ou rejoint un cycle manuel en cours du plan, au rang choisi
     * ou au premier rang libre.
     *
     * @throws \DomainException si la saisie est incohérente ou si les espèces ne suffisent pas
     */
    public function addPosition(TradingPlan $plan, ManualPosition $position): Line
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
        $this->validate($position);
        $joinedCycle = $this->joinableCycle($plan, $position);
        $rank = $this->rank($joinedCycle, $position);

        $fees = $this->fees($position->fees, $position->quantity, $position->vehiclePrice);
        $cost = $position->quantity * $position->vehiclePrice + $fees;
        $valuation = $this->planValuator->valuate($plan, $position->vehiclePrice, $position->tradeDate);
        if ($valuation->cash < $cost) {
            // Les espèces tiennent compte de tous les achats enregistrés, même postérieurs : l'argent déjà investi depuis
            // n'est plus disponible
            throw new \DomainException(sprintf('Espèces insuffisantes : %s € disponibles pour un achat de %s €%s.', $this->format($valuation->cash), $this->format($cost), $fees > 0 ? ', frais compris' : ''));
        }

        $sellTarget = $this->sellTarget($plan, $vehicle, $position);

        $cycle = $joinedCycle ?? (new Cycle())
            ->setOrigin(CycleOrigin::MANUAL)
            ->setIsActive(false)
            ->setStatus($position->isCore ? CycleStatus::CLOSED : CycleStatus::RUNNING)
            ->setEntrypoint($this->decimal($position->underlyingPrice))
            ->setReferenceHigh($this->decimal($position->underlyingPrice))
            ->setTriggeredOn($position->tradeDate)
            ->setClosedOn($position->isCore ? $position->tradeDate : null);
        if (null !== $joinedCycle) {
            $this->extend($joinedCycle, $position, $rank);
        }

        $line = (new Line())
            ->setRank($rank)
            ->setIsCore($position->isCore)
            ->setStatus(LineStatus::RUNNING)
            ->setUnderlyingBuyLimit($this->decimal($position->underlyingPrice))
            ->setVehicleBuyLimit($this->decimal($position->vehiclePrice))
            ->setVehicleSellTarget(null === $sellTarget ? null : $this->decimal($sellTarget))
            ->setInitialQuantity($position->quantity)
            ->setQuantity($position->quantity);

        $execution = (new Execution())
            ->setSide(ExecutionSide::BUY)
            ->setOrigin(LogOrigin::USER)
            ->setTradeDate($position->tradeDate)
            ->setQuantity($position->quantity)
            ->setPrice($this->decimal($position->vehiclePrice))
            ->setFees(number_format($fees, 2, '.', ''))
            ->setUnderlyingPrice($this->decimal($position->underlyingPrice))
            ->setExposureBefore(number_format(min($this->planValuator->valuateAt($plan, $position->vehiclePrice, $position->tradeDate)->exposurePercent, 999.99), 2, '.', ''));

        $line->addExecution($execution);
        $cycle->addLine($line);
        $plan->addCycle($cycle);
        $this->entityManager->persist($cycle);
        $this->entityManager->persist($line);

        // L'achat doit être en base pour que le recalcul le trouve parmi les opérations du plan. Seules les ventes qui le
        // suivent changent : un achat à la date du jour n'en touche aucune.
        $this->entityManager->flush();
        $recalculatedSales = $this->saleRecalculator->recalculateAfter($plan, $execution);

        $message = sprintf(
            'Position ajoutée à la main : achat de %d %s à %s € le %s, %s%s%s%s',
            $position->quantity,
            $vehicle->getSymbol(),
            $this->format($position->vehiclePrice),
            $position->tradeDate->format('d/m/Y'),
            $fees > 0 ? sprintf('frais %s €, ', $this->format($fees)) : '',
            $this->placement($joinedCycle, $rank),
            null === $sellTarget ? 'en CORE' : sprintf('cible %s €', $this->format($sellTarget)),
            $recalculatedSales > 0 ? sprintf(', PRU et plus-value de %d %s', $recalculatedSales, 1 === $recalculatedSales ? 'vente recalculée' : 'ventes recalculées') : '',
        );
        $this->tradeLogger->log(LogAction::BUY, $message, $line, LogContext::RUNNING, $position->tradeDate, [
            'quantity' => $position->quantity,
            'price' => $execution->getPrice(),
            'fees' => $execution->getFees(),
            'underlyingPrice' => $execution->getUnderlyingPrice(),
            'vehicleSellTarget' => $line->getVehicleSellTarget(),
            'isCore' => $position->isCore,
            'rank' => $rank,
            'joinedCycle' => $joinedCycle?->getId(),
            'recalculatedSales' => $recalculatedSales,
        ], LogOrigin::USER);

        // Une position CORE peut compléter le CORE : les ordres en attente deviennent alors des ordres de trading. Le
        // recalcul relit les parts détenues en base, donc l'achat doit y être déjà.
        $this->entityManager->flush();
        $this->pendingCoreRefresher->refreshAtLastClose($plan);
        $this->entityManager->flush();

        return $line;
    }

    /**
     * Retire un ordre en attente à la demande de l'utilisateur, comme le moteur le fait : un ordre jamais saisi chez le
     * courtier est supprimé, un ordre saisi reste affiché, à annuler chez le courtier.
     *
     * @return bool Vrai si l'ordre reste à annuler chez le courtier
     *
     * @throws \DomainException si l'ordre n'est plus en attente, ou s'il est le dernier du cycle en attente
     */
    public function withdrawOrder(Line $line): bool
    {
        if (LineStatus::WAITING !== $line->getStatus()) {
            throw new \DomainException("Cet ordre n'est plus en attente.");
        }
        if (!$this->canWithdraw($line)) {
            throw new \DomainException("C'est le dernier ordre du cycle en attente : le moteur en a besoin pour suivre le marché.");
        }

        $this->pendingOrderRemover->removeLine($line, $this->today(), "retiré par l'utilisateur", LogOrigin::USER);
        $this->entityManager->flush();

        return LineStatus::CANCELLED === $line->getStatus();
    }

    /**
     * Le cycle en attente du moteur doit garder au moins un ordre : vide, il ne serait jamais déclenché, et le moteur
     * n'en ouvrirait pas d'autre. Les ordres restants d'un cycle déjà déclenché peuvent tous être retirés.
     */
    public function canWithdraw(Line $line): bool
    {
        $cycle = $line->getCycle();
        if (LineStatus::WAITING !== $line->getStatus() || null === $cycle) {
            return false;
        }
        if (CycleStatus::WAITING !== $cycle->getStatus() || CycleOrigin::WORKFLOW !== $cycle->getOrigin()) {
            return true;
        }

        return $cycle->getLines()->filter(static fn (Line $other): bool => LineStatus::WAITING === $other->getStatus())->count() > 1;
    }

    /**
     * Enregistre la vente, en tout ou en partie, d'une ligne de trading décidée par l'utilisateur.
     *
     * Les règles de phase ne s'appliquent pas : aucune part n'est conservée dans le CORE. Les ordres en attente du cycle
     * sont gardés, la stratégie continuant de suivre le marché ; le moteur clôt le cycle s'il ne lui reste plus rien.
     *
     * @return float Frais de courtage de la vente (€)
     *
     * @throws \DomainException si la ligne n'est pas une ligne de trading détenue, ou si la saisie est incohérente
     */
    public function sellLine(Line $line, ManualSale $sale): float
    {
        if ($line->isCore()) {
            throw new \DomainException('Les parts CORE se vendent par quantité, depuis la ligne du CORE.');
        }
        if (LineStatus::RUNNING !== $line->getStatus() || $line->getQuantity() <= 0) {
            throw new \DomainException("Cette ligne n'est plus détenue.");
        }
        $plan = $line->getCycle()?->getTradingPlan() ?? throw new \LogicException('La ligne doit appartenir à un plan.');
        $this->validateSale($sale, $line->getQuantity(), 'La ligne');
        $this->denyBeforePurchase($line, $sale);

        // La situation du plan est celle de la date de vente : une vente antidatée ignore les achats qui la suivent
        $valuation = $this->planValuator->valuateAt($plan, $sale->vehiclePrice, $sale->tradeDate);
        $fees = $this->fees($sale->fees, $sale->quantity, $sale->vehiclePrice);
        $execution = $this->saleRecorder->record($line, $plan, $sale->quantity, $sale->vehiclePrice, $valuation, $sale->tradeDate, LogOrigin::USER, $sale->underlyingPrice, $fees);

        $line->setQuantity($line->getQuantity() - $sale->quantity);
        if (0 === $line->getQuantity()) {
            $line->setStatus(LineStatus::CLOSED);
        }

        $this->recalculateLaterSales($plan, [$execution]);
        $this->entityManager->flush();

        return $fees;
    }

    /**
     * Enregistre la vente de parts CORE décidée par l'utilisateur, en commençant par les lignes achetées le plus tôt,
     * comme le fait le moteur en phase 4.
     *
     * @return float Frais de courtage de la vente entière (€), répartis entre les lignes vendues
     *
     * @throws \DomainException si le CORE ne détient pas assez de parts, ou si la saisie est incohérente
     */
    public function sellCore(TradingPlan $plan, ManualSale $sale): float
    {
        $coreLines = $this->lineRepository->findCoreOldestFirst($plan);
        $coreQuantity = array_sum(array_map(static fn (Line $line): int => $line->getQuantity(), $coreLines));
        $this->validateSale($sale, $coreQuantity, 'Le CORE');

        // Seules les lignes effectivement vendues doivent avoir été achetées avant la date de vente
        $remaining = $sale->quantity;
        foreach ($coreLines as $line) {
            if ($remaining <= 0) {
                break;
            }
            $this->denyBeforePurchase($line, $sale);
            $remaining -= $line->getQuantity();
        }

        $valuation = $this->planValuator->valuateAt($plan, $sale->vehiclePrice, $sale->tradeDate);
        $fees = $this->fees($sale->fees, $sale->quantity, $sale->vehiclePrice);
        $executions = $this->saleRecorder->recordCore($plan, $sale->quantity, $sale->vehiclePrice, $valuation, $sale->tradeDate, LogOrigin::USER, $sale->underlyingPrice, $fees);

        if ([] !== $executions) {
            $this->recalculateLaterSales($plan, $executions);
        }
        $this->entityManager->flush();

        return $fees;
    }

    /**
     * Remplace le prix d'achat enregistré par le prix payé chez le courtier, hors frais, et corrige ses frais.
     *
     * Un reliquat de phase 2 n'a pas d'achat propre : c'est l'achat de sa ligne d'origine qui est corrigé. Les ventes
     * déjà enregistrées gardent leur phase et leurs quantités ; leur PRU et leur plus-value sont recalculés.
     *
     * @param float|null $fees Frais de l'achat (€) ; inchangés si absents, même si le prix change de tranche dans la grille
     *
     * @throws \DomainException si la ligne n'a pas été achetée, si le prix est incohérent ou si les espèces ne suffisent pas
     */
    public function correctPurchasePrice(Line $line, float $price, ?float $fees = null): PriceCorrection
    {
        $purchase = $this->findPurchase($line) ?? throw new \DomainException("Cette ligne n'a pas encore été achetée.");
        $boughtLine = $purchase->getLine() ?? throw new \LogicException("L'achat doit appartenir à une ligne.");
        $cycle = $boughtLine->getCycle() ?? throw new \LogicException('La ligne doit avoir un cycle.');
        $plan = $cycle->getTradingPlan() ?? throw new \LogicException('La ligne doit appartenir à un plan.');
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');

        // Le prix est enregistré avec quatre décimales : tout est calculé à partir de cette valeur
        $price = round($price, 4);
        $formerPrice = (float) $purchase->getPrice();
        if ($price <= 0) {
            throw new \DomainException('Le prix doit être supérieur à zéro.');
        }
        $this->denyNegativeFees($fees);
        $formerFees = (float) $purchase->getFees();
        $fees = null === $fees ? $formerFees : round($fees, 2);
        if ($price === $formerPrice && $fees === $formerFees) {
            throw new \DomainException('Ce prix et ces frais sont déjà ceux qui sont enregistrés.');
        }
        $this->denyOverdraft($plan, (int) $purchase->getQuantity() * ($price - $formerPrice) + $fees - $formerFees);

        $formerTarget = $boughtLine->getVehicleSellTarget();
        $target = $this->correctedTarget($boughtLine, $plan, $vehicle, $formerPrice, $price);

        $purchase->setPrice($this->decimal($price))->setFees(number_format($fees, 2, '.', ''));
        $boughtLine->setVehicleSellTarget($target);
        if (CycleOrigin::MANUAL === $cycle->getOrigin()) {
            // Sans ordre calculé par le moteur, la limite d'une position saisie à la main est son prix d'achat
            $boughtLine->setVehicleBuyLimit($this->decimal($price));
        }
        $recalculatedSales = $this->saleRecalculator->recalculateAfter($plan, $purchase);

        $lastClose = $this->quoteRepository->findLastClose($vehicle, $this->today());
        $correction = new PriceCorrection(
            $formerPrice,
            $price,
            null === $formerTarget ? null : (float) $formerTarget,
            null === $target ? null : (float) $target,
            $formerTarget !== $target && null !== $target && null !== $lastClose && (float) $target <= $lastClose,
            $formerFees,
            $fees,
        );

        $message = sprintf(
            '%s : %d %s du %s, %s%s',
            $correction->title(),
            $purchase->getQuantity(),
            $vehicle->getSymbol(),
            $purchase->getTradeDate()?->format('d/m/Y'),
            $correction->change(),
            $correction->isTargetChanged() ? ', cible '.$correction->targetChange() : '',
        );
        $this->tradeLogger->log(LogAction::BUY, $message, $boughtLine, LogContext::RUNNING, $this->today(), [
            'formerPrice' => $this->decimal($formerPrice),
            'price' => $purchase->getPrice(),
            'formerFees' => number_format($formerFees, 2, '.', ''),
            'fees' => $purchase->getFees(),
            'formerVehicleSellTarget' => $formerTarget,
            'vehicleSellTarget' => $target,
            'recalculatedSales' => $recalculatedSales,
        ], LogOrigin::USER);

        $this->entityManager->flush();

        return $correction;
    }

    /**
     * La cible suit le prix corrigé si elle vient du calcul et que la ligne est encore détenue. Une cible saisie à la main
     * est gardée, sauf si elle ne dépasse plus le prix payé.
     */
    private function correctedTarget(Line $line, TradingPlan $plan, Instrument $vehicle, float $formerPrice, float $price): ?string
    {
        $formerTarget = $line->getVehicleSellTarget();
        if (null === $formerTarget || $price === $formerPrice || LineStatus::RUNNING !== $line->getStatus()) {
            return $formerTarget;
        }

        $calculate = fn (float $buyPrice): string => $this->decimal($this->sellTargetCalculator->calculate($buyPrice, (float) $plan->getSellTargetPercent(), (float) $vehicle->getLeverage()));
        if ($formerTarget !== $calculate($formerPrice) && (float) $formerTarget > $price) {
            return $formerTarget;
        }

        return $calculate($price);
    }

    /**
     * Frais saisis, ou calculés par la grille du courtier à partir du montant de l'ordre.
     */
    private function fees(?float $fees, int $quantity, float $price): float
    {
        if (null !== $fees) {
            return round($fees, 2);
        }
        $amount = round($quantity * $price, 2);

        return $amount > 0 ? $this->feeCalculator->calculate($amount) : 0.0;
    }

    /**
     * Une vente antidatée change les parts détenues aux dates qui suivent : le PRU et la plus-value des ventes enregistrées
     * après elle sont recalculés. Le résultat est écrit au journal si au moins une vente est touchée.
     *
     * @param non-empty-list<Execution> $order Ventes d'un même ordre : elles ont la même date et le même PRU, et seules les
     *                                         ventes enregistrées après la dernière d'entre elles sont recalculées
     */
    private function recalculateLaterSales(TradingPlan $plan, array $order): void
    {
        // Les exécutions doivent être en base pour que le recalcul les trouve parmi les opérations du plan, et pour que
        // leurs identifiants disent laquelle est la dernière
        $this->entityManager->flush();
        $last = $order[0];
        foreach ($order as $sale) {
            if ((int) $sale->getId() > (int) $last->getId()) {
                $last = $sale;
            }
        }

        $count = $this->saleRecalculator->recalculateAfter($plan, $last);
        $line = $last->getLine();
        if (0 === $count || null === $line) {
            return;
        }

        $this->tradeLogger->log(
            LogAction::SELL,
            sprintf('Vente antidatée du %s : PRU et plus-value de %d %s recalculés', $last->getTradeDate()?->format('d/m/Y'), $count, 1 === $count ? 'vente postérieure' : 'ventes postérieures'),
            $line,
            LogContext::CLOSED,
            $last->getTradeDate(),
            ['recalculatedSales' => $count],
            LogOrigin::USER,
        );
    }

    private function denyNegativeFees(?float $fees): void
    {
        if (null !== $fees && $fees < 0) {
            throw new \DomainException('Les frais ne peuvent pas être négatifs.');
        }
    }

    /**
     * Une baisse du prix est toujours acceptée : elle rend des espèces.
     */
    private function denyOverdraft(TradingPlan $plan, float $extraCost): void
    {
        $portfolio = $plan->getPortfolio() ?? throw new \LogicException('Le plan doit avoir un portefeuille.');
        $cash = $this->planValuator->cash($portfolio, $this->today());
        if ($extraCost > 0 && round($cash - $extraCost, 2) < 0) {
            throw new \DomainException(sprintf('Espèces insuffisantes : %s € disponibles pour un surcoût de %s €.', $this->format($cash), $this->format($extraCost)));
        }
    }

    private function validateSale(ManualSale $sale, int $heldQuantity, string $holder): void
    {
        if ($sale->quantity <= 0) {
            throw new \DomainException('La quantité doit être supérieure à zéro.');
        }
        if ($sale->quantity > $heldQuantity) {
            throw new \DomainException(sprintf('%s ne détient que %d part%s.', $holder, $heldQuantity, $heldQuantity > 1 ? 's' : ''));
        }
        if ($sale->vehiclePrice <= 0 || $sale->underlyingPrice <= 0) {
            throw new \DomainException('Les cours doivent être supérieurs à zéro.');
        }
        $this->denyNegativeFees($sale->fees);
        if ($sale->tradeDate > $this->today()) {
            throw new \DomainException('La date de vente ne peut pas être dans le futur.');
        }
    }

    private function denyBeforePurchase(Line $line, ManualSale $sale): void
    {
        $purchaseDate = $this->findPurchase($line)?->getTradeDate();
        if (null !== $purchaseDate && $sale->tradeDate < $purchaseDate) {
            throw new \DomainException(sprintf("La date de vente précède l'achat des parts vendues, le %s.", $purchaseDate->format('d/m/Y')));
        }
    }

    /**
     * Achat d'une ligne ; null si elle n'a pas encore été achetée. Un reliquat de phase 2 n'a pas d'achat propre : son achat
     * est celui de sa ligne d'origine.
     */
    public function findPurchase(Line $line): ?Execution
    {
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::BUY === $execution->getSide()) {
                return $execution;
            }
        }

        $parent = $line->getParentLine();

        return null === $parent ? null : $this->findPurchase($parent);
    }

    /**
     * Cycle manuel en cours du plan à rejoindre ; null pour une position qui crée son propre cycle.
     *
     * Le cycle en attente du moteur ne peut pas recevoir de position : il passerait en cours, et la grille serait recalculée.
     */
    private function joinableCycle(TradingPlan $plan, ManualPosition $position): ?Cycle
    {
        $cycle = $position->cycle;
        if (null === $cycle) {
            return null;
        }
        if (CycleOrigin::MANUAL !== $cycle->getOrigin() || CycleStatus::RUNNING !== $cycle->getStatus() || $cycle->getTradingPlan() !== $plan) {
            throw new \DomainException('Seul un cycle manuel en cours de ce plan peut recevoir une position.');
        }

        return $cycle;
    }

    /**
     * Rang choisi, ou premier rang libre du cycle rejoint ; 1 dans un nouveau cycle.
     */
    private function rank(?Cycle $cycle, ManualPosition $position): int
    {
        $taken = null === $cycle ? [] : array_values(array_filter(array_map(static fn (Line $line): ?int => $line->getRank(), $cycle->getLines()->toArray())));
        if (null !== $position->rank) {
            if (in_array($position->rank, $taken, true)) {
                throw new \DomainException(sprintf('Le rang %d est déjà pris dans ce cycle.', $position->rank));
            }

            return $position->rank;
        }

        $rank = 1;
        while (in_array($rank, $taken, true)) {
            ++$rank;
        }

        return $rank;
    }

    /**
     * Le cycle rejoint commence au plus ancien achat de ses lignes ; une ligne au rang 1 fixe son point d'entrée.
     */
    private function extend(Cycle $cycle, ManualPosition $position, int $rank): void
    {
        if (null === $cycle->getTriggeredOn() || $position->tradeDate < $cycle->getTriggeredOn()) {
            $cycle->setTriggeredOn($position->tradeDate);
        }
        if (1 === $rank) {
            $cycle
                ->setEntrypoint($this->decimal($position->underlyingPrice))
                ->setReferenceHigh($this->decimal(max($position->underlyingPrice, (float) $cycle->getReferenceHigh())));
        }
    }

    /**
     * Place de la ligne dans le journal : rien pour le rang 1 d'un nouveau cycle, comme avant le choix du rang.
     */
    private function placement(?Cycle $joinedCycle, int $rank): string
    {
        if (null !== $joinedCycle) {
            return sprintf('R%d du cycle du %s, ', $rank, $joinedCycle->getTriggeredOn()?->format('d/m/Y'));
        }

        return 1 === $rank ? '' : sprintf('R%d, ', $rank);
    }

    private function validate(ManualPosition $position): void
    {
        if ($position->quantity <= 0) {
            throw new \DomainException('La quantité doit être supérieure à zéro.');
        }
        if ($position->vehiclePrice <= 0 || $position->underlyingPrice <= 0) {
            throw new \DomainException('Les cours doivent être supérieurs à zéro.');
        }
        $this->denyNegativeFees($position->fees);
        if ($position->tradeDate > $this->today()) {
            throw new \DomainException("La date d'achat ne peut pas être dans le futur.");
        }
        if ($position->isCore && (null !== $position->cycle || null !== $position->rank)) {
            throw new \DomainException('Une position CORE a son propre cycle : ni cycle ni rang à choisir.');
        }
        if (null !== $position->rank && $position->rank <= 0) {
            throw new \DomainException('Le rang doit être supérieur à zéro.');
        }
        if ($position->isCore && null !== $position->vehicleSellTarget) {
            throw new \DomainException("Une position CORE n'a pas de cible de revente.");
        }
        if (null !== $position->vehicleSellTarget && $position->vehicleSellTarget <= $position->vehiclePrice) {
            throw new \DomainException("La cible de revente doit dépasser le prix d'achat.");
        }
    }

    /**
     * Une cible déjà atteinte ferait vendre la position dès la séance suivante : la saisie est refusée.
     */
    private function sellTarget(TradingPlan $plan, Instrument $vehicle, ManualPosition $position): ?float
    {
        if ($position->isCore) {
            return null;
        }

        $target = $position->vehicleSellTarget
            ?? $this->sellTargetCalculator->calculate($position->vehiclePrice, (float) $plan->getSellTargetPercent(), (float) $vehicle->getLeverage());

        $lastClose = $this->quoteRepository->findLastClose($vehicle, $this->today());
        if (null !== $lastClose && $target <= $lastClose) {
            throw new \DomainException(sprintf('La cible de revente (%s €) est déjà atteinte par le dernier cours (%s €) : le moteur vendrait la position dès la prochaine séance. Saisis-la en CORE ou avec une cible plus haute.', $this->format($target), $this->format($lastClose)));
        }

        return $target;
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0);
    }

    private function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }

    private function format(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}
