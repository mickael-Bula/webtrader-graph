<?php

declare(strict_types=1);

namespace App\Service;

use App\Broker\BrokerageFeeCalculator;
use App\Broker\BrokerOrderStateResolver;
use App\Entity\CashMovement;
use App\Entity\Line;
use App\Entity\Portfolio;
use App\Enum\BrokerOrderState;
use App\Enum\CashMovementType;
use App\Enum\LineStatus;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LineRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Enregistre les apports et les retraits d'espèces d'un portefeuille, corrige son capital initial, et en garde la trace
 * au journal de ses plans.
 *
 * Un retrait, comme la suppression d'un apport, ne peut pas dépasser le disponible : les espèces moins ce que bloquent
 * les ordres d'achat en attente et ceux à annuler chez le courtier, pour que ces ordres puissent toujours s'exécuter.
 */
final readonly class CashMovementRecorder
{
    public function __construct(
        private PlanValuator $planValuator,
        private LineRepository $lineRepository,
        private BrokerOrderStateResolver $brokerOrderStateResolver,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private BrokerageFeeCalculator $feeCalculator,
    ) {
    }

    /**
     * @throws \DomainException si le montant n'est pas positif ou si la date est future
     */
    public function deposit(Portfolio $portfolio, float $amount, \DateTimeImmutable $valueDate, ?string $comment = null): CashMovement
    {
        return $this->record($portfolio, CashMovementType::DEPOSIT, $amount, $valueDate, $comment);
    }

    /**
     * @throws \DomainException si le montant n'est pas positif, si la date est future ou si le retrait dépasse le disponible
     */
    public function withdraw(Portfolio $portfolio, float $amount, \DateTimeImmutable $valueDate, ?string $comment = null): CashMovement
    {
        $this->denyAboveAvailable($portfolio, $amount, 'Retrait impossible');

        return $this->record($portfolio, CashMovementType::WITHDRAWAL, $amount, $valueDate, $comment);
    }

    /**
     * Supprime un mouvement saisi par erreur. Supprimer un apport retire son montant des espèces.
     *
     * @throws \DomainException si la suppression d'un apport ferait dépasser le disponible
     */
    public function delete(CashMovement $movement): void
    {
        $portfolio = $movement->getPortfolio() ?? throw new \LogicException('Le mouvement doit avoir un portefeuille.');
        if (CashMovementType::DEPOSIT === $movement->getType()) {
            $this->denyAboveAvailable($portfolio, (float) $movement->getAmount(), 'Suppression impossible');
        }

        $this->log($portfolio, 'Suppression : '.$this->describe($movement), $movement, deleted: true);
        $portfolio->getCashMovements()->removeElement($movement);
        $this->entityManager->remove($movement);
        $this->entityManager->flush();
    }

    /**
     * Corrige le capital initial pour que les espèces de l'application égalent le solde lu chez le courtier.
     *
     * Le capital est modifié sans apport ni retrait : l'écart vient d'une erreur de départ, par exemple des titres achetés
     * avant la stratégie et saisis depuis. Une baisse ne peut pas dépasser le disponible, comme un retrait.
     *
     * @return float Nouveau capital initial (€)
     *
     * @throws \DomainException si le solde est négatif, s'il égale déjà les espèces, ou si la baisse dépasse le disponible
     */
    public function alignCashWithBroker(Portfolio $portfolio, float $brokerCash): float
    {
        if ($brokerCash < 0) {
            throw new \DomainException('Le solde espèces ne peut pas être négatif.');
        }

        $cash = $this->planValuator->cash($portfolio, $this->today());
        $gap = round($brokerCash - $cash, 2);
        if (0.0 === $gap) {
            throw new \DomainException(sprintf("Les espèces de l'application sont déjà de %s € : rien à corriger.", $this->format($cash)));
        }
        if ($gap < 0) {
            $this->denyAboveAvailable($portfolio, -$gap, 'Correction impossible');
        }

        $oldCapital = (float) $portfolio->getInitialCapital();
        $newCapital = round($oldCapital + $gap, 2);
        if ($newCapital <= 0) {
            throw new \DomainException(sprintf('Le capital initial deviendrait de %s € : il doit rester supérieur à zéro.', $this->format($newCapital)));
        }

        $portfolio->setInitialCapital(number_format($newCapital, 2, '.', ''));
        $message = sprintf(
            'Capital initial corrigé : %s € → %s € (espèces recalées sur %s € chez le courtier)',
            $this->format($oldCapital),
            $this->format($newCapital),
            $this->format($brokerCash),
        );
        foreach ($portfolio->getTradingPlans() as $plan) {
            $this->tradeLogger->log(LogAction::SETUP, $message, $plan, LogContext::PARAM, $this->today(), [
                'oldInitialCapital' => number_format($oldCapital, 2, '.', ''),
                'newInitialCapital' => $portfolio->getInitialCapital(),
                'brokerCash' => number_format($brokerCash, 2, '.', ''),
            ], LogOrigin::USER);
        }
        $this->entityManager->flush();

        return $newCapital;
    }

    /**
     * Espèces non bloquées par un ordre (€), comme le « disponible » du dashboard.
     */
    public function availableCash(Portfolio $portfolio): float
    {
        return $this->planValuator->cash($portfolio, $this->today()) - $this->blockedAmount($portfolio);
    }

    private function record(Portfolio $portfolio, CashMovementType $type, float $amount, \DateTimeImmutable $valueDate, ?string $comment): CashMovement
    {
        if ($amount <= 0) {
            throw new \DomainException('Le montant doit être supérieur à zéro.');
        }
        if ($valueDate > $this->today()) {
            throw new \DomainException('La date ne peut pas être dans le futur.');
        }
        $comment = null === $comment || '' === trim($comment) ? null : trim($comment);

        $movement = (new CashMovement())
            ->setType($type)
            ->setAmount(number_format($amount, 2, '.', ''))
            ->setValueDate($valueDate)
            ->setComment($comment);
        $portfolio->addCashMovement($movement);
        $this->entityManager->persist($movement);

        $this->log($portfolio, $this->describe($movement), $movement);
        $this->entityManager->flush();

        return $movement;
    }

    private function denyAboveAvailable(Portfolio $portfolio, float $amount, string $action): void
    {
        $available = $this->availableCash($portfolio);
        if ($amount > $available + 0.005) {
            throw new \DomainException(sprintf('%s : %s € disponibles, une fois retirés les %s € bloqués par les ordres en attente.', $action, $this->format(max($available, 0.0)), $this->format($this->blockedAmount($portfolio))));
        }
    }

    /**
     * Montant bloqué par les ordres (€), calculé comme Dashboard::blockedAmount() : quantité × limite des ordres en
     * attente, et quantité × limite saisies chez le courtier des ordres à y annuler, plus les frais estimés.
     */
    private function blockedAmount(Portfolio $portfolio): float
    {
        $today = $this->today();
        $blocked = 0.0;
        foreach ($portfolio->getTradingPlans() as $plan) {
            $pendingOrders = $this->lineRepository->findPendingOrders($plan);
            $ordersToCancel = [];
            foreach ($pendingOrders as $order) {
                $blocked += $order->getInitialQuantity() * (float) $order->getVehicleBuyLimit();
            }
            foreach ($this->lineRepository->findPlacedOrders($plan) as $order) {
                if ($this->isToCancel($order, $today)) {
                    $blocked += (int) $order->getPlacedQuantity() * (float) $order->getPlacedVehicleLimit();
                    $ordersToCancel[] = $order;
                }
            }
            $blocked += $this->feeCalculator->estimate($pendingOrders, $ordersToCancel);
        }

        return $blocked;
    }

    private function isToCancel(Line $order, \DateTimeImmutable $today): bool
    {
        return LineStatus::CANCELLED === $order->getStatus() && BrokerOrderState::TO_CANCEL === $this->brokerOrderStateResolver->resolve($order, $today);
    }

    /**
     * Trace au journal de chaque plan du portefeuille : le journal du dashboard ne montre que celles d'un plan.
     */
    private function log(Portfolio $portfolio, string $message, CashMovement $movement, bool $deleted = false): void
    {
        $payload = [
            'type' => $movement->getType()?->value,
            'amount' => $movement->getAmount(),
            'valueDate' => $movement->getValueDate()?->format('Y-m-d'),
            'deleted' => $deleted,
        ];
        $marketDate = $deleted ? $this->today() : $movement->getValueDate();
        foreach ($portfolio->getTradingPlans() as $plan) {
            $this->tradeLogger->log(LogAction::CASH_MOVEMENT, $message, $plan, null, $marketDate, $payload, LogOrigin::USER);
        }
    }

    private function describe(CashMovement $movement): string
    {
        return sprintf(
            '%s de %s € le %s%s',
            CashMovementType::DEPOSIT === $movement->getType() ? 'Apport' : 'Retrait',
            $this->format((float) $movement->getAmount()),
            $movement->getValueDate()?->format('d/m/Y'),
            null === $movement->getComment() ? '' : ' ('.$movement->getComment().')',
        );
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
