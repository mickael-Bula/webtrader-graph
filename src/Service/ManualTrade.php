<?php

declare(strict_types=1);

namespace App\Service;

use App\Engine\PendingOrderRemover;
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
use App\Repository\QuoteRepository;
use App\Strategy\SellTargetCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Actions saisies à la main, hors du moteur : positions déjà achetées, ordres retirés.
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
    ) {
    }

    /**
     * Enregistre une position déjà achetée chez le courtier, dans un cycle manuel qui lui est propre.
     *
     * Le cycle n'est jamais actif : il ne déplace pas la grille du moteur. Une position CORE n'ayant rien à vendre
     * avant la phase 4, son cycle est clôturé dès sa création, comme un cycle du moteur qui ne garde que du CORE.
     *
     * @throws \DomainException si la saisie est incohérente ou si les espèces ne suffisent pas
     */
    public function addPosition(TradingPlan $plan, ManualPosition $position): Line
    {
        $vehicle = $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
        $this->validate($position);

        $cost = $position->quantity * $position->vehiclePrice;
        $valuation = $this->planValuator->valuate($plan, $position->vehiclePrice, $position->tradeDate);
        if ($valuation->cash < $cost) {
            // Les espèces tiennent compte de tous les achats enregistrés, même postérieurs : l'argent déjà investi depuis
            // n'est plus disponible
            throw new \DomainException(sprintf('Espèces insuffisantes : %s € disponibles pour un achat de %s €.', $this->format($valuation->cash), $this->format($cost)));
        }

        $sellTarget = $this->sellTarget($plan, $vehicle, $position);

        $cycle = (new Cycle())
            ->setOrigin(CycleOrigin::MANUAL)
            ->setIsActive(false)
            ->setStatus($position->isCore ? CycleStatus::CLOSED : CycleStatus::RUNNING)
            ->setEntrypoint($this->decimal($position->underlyingPrice))
            ->setReferenceHigh($this->decimal($position->underlyingPrice))
            ->setTriggeredOn($position->tradeDate)
            ->setClosedOn($position->isCore ? $position->tradeDate : null);

        $line = (new Line())
            ->setRank(1)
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
            ->setUnderlyingPrice($this->decimal($position->underlyingPrice))
            ->setExposureBefore(number_format(min($valuation->exposurePercent, 999.99), 2, '.', ''));

        $line->addExecution($execution);
        $cycle->addLine($line);
        $plan->addCycle($cycle);
        $this->entityManager->persist($cycle);

        $message = sprintf(
            'Position ajoutée à la main : achat de %d %s à %s € le %s, %s',
            $position->quantity,
            $vehicle->getSymbol(),
            $this->format($position->vehiclePrice),
            $position->tradeDate->format('d/m/Y'),
            null === $sellTarget ? 'en CORE' : sprintf('cible %s €', $this->format($sellTarget)),
        );
        $this->tradeLogger->log(LogAction::BUY, $message, $line, LogContext::RUNNING, $position->tradeDate, [
            'quantity' => $position->quantity,
            'price' => $execution->getPrice(),
            'underlyingPrice' => $execution->getUnderlyingPrice(),
            'vehicleSellTarget' => $line->getVehicleSellTarget(),
            'isCore' => $position->isCore,
        ], LogOrigin::USER);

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

    private function validate(ManualPosition $position): void
    {
        if ($position->quantity <= 0) {
            throw new \DomainException('La quantité doit être supérieure à zéro.');
        }
        if ($position->vehiclePrice <= 0 || $position->underlyingPrice <= 0) {
            throw new \DomainException('Les cours doivent être supérieurs à zéro.');
        }
        if ($position->tradeDate > $this->today()) {
            throw new \DomainException("La date d'achat ne peut pas être dans le futur.");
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
