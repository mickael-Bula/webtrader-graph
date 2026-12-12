<?php

declare(strict_types=1);

namespace App\Broker;

use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Enum\BrokerOrderState;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LineRepository;
use App\Service\TradeLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Enregistre les confirmations de l'utilisateur : ordres saisis ou annulés chez le courtier.
 */
final readonly class OrderPlacement
{
    public function __construct(
        private BrokerOrderStateResolver $stateResolver,
        private LineRepository $lineRepository,
        private TradeLogger $tradeLogger,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        #[Autowire(param: 'app.order_validity_months')]
        private int $validityMonths,
    ) {
    }

    /**
     * Date de validité proposée pour un ordre saisi aujourd'hui.
     */
    public function defaultExpiry(): \DateTimeImmutable
    {
        return $this->today()->modify(sprintf('+%d months', $this->validityMonths));
    }

    /**
     * Confirme la saisie d'un ordre chez le courtier, tel qu'il est calculé aujourd'hui.
     *
     * Un ordre déjà à jour est laissé tel quel : c'est le cas d'un formulaire envoyé deux fois.
     *
     * @return bool false si l'ordre était déjà enregistré comme saisi
     *
     * @throws \DomainException si l'ordre n'est pas à saisir, ou si sa validité est déjà dépassée
     */
    public function markPlaced(Line $line, \DateTimeImmutable $expiresAt): bool
    {
        if (BrokerOrderState::UP_TO_DATE === $this->stateResolver->resolve($line, $this->today())) {
            return false;
        }

        $this->place($line, $expiresAt);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Confirme la saisie de tous les ordres à saisir, à modifier ou à renouveler d'un plan.
     *
     * @return int Nombre d'ordres confirmés
     */
    public function markAllPlaced(TradingPlan $plan, \DateTimeImmutable $expiresAt): int
    {
        $count = 0;
        foreach ($this->lineRepository->findPendingOrders($plan) as $line) {
            if ($this->stateResolver->resolve($line, $this->today())?->isSettledByPlacement()) {
                $this->place($line, $expiresAt);
                ++$count;
            }
        }
        $this->entityManager->flush();

        return $count;
    }

    /**
     * Confirme qu'un ordre annulé par la stratégie l'a aussi été chez le courtier.
     *
     * @throws \DomainException si l'ordre n'est pas à annuler
     */
    public function confirmCancellation(Line $line): void
    {
        if (BrokerOrderState::TO_CANCEL !== $this->stateResolver->resolve($line, $this->today())) {
            throw new \DomainException("Cet ordre n'est pas à annuler chez le courtier.");
        }

        $this->log($line, LogAction::POSITION_CLEANUP, "Ordre d'achat annulé chez le courtier : %d %s à %s €", $line->getPlacedQuantity(), $line->getPlacedVehicleLimit());
        $line->clearPlacement();
        $this->entityManager->flush();
    }

    private function place(Line $line, \DateTimeImmutable $expiresAt): void
    {
        if (!$this->stateResolver->resolve($line, $this->today())?->isSettledByPlacement()) {
            throw new \DomainException("Cet ordre n'est pas à saisir chez le courtier.");
        }
        if ($expiresAt < $this->today()) {
            throw new \DomainException('La date de validité est déjà passée.');
        }

        $line->markPlaced($expiresAt);
        $this->log(
            $line,
            LogAction::PENDING_ORDER_CREATE,
            "Ordre d'achat saisi chez le courtier : %d %s à %s €, valable jusqu'au ".$expiresAt->format('d/m/Y'),
            $line->getPlacedQuantity(),
            $line->getPlacedVehicleLimit(),
            ['expiresAt' => $expiresAt->format('Y-m-d')],
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function log(Line $line, LogAction $action, string $format, ?int $quantity, ?string $limit, array $payload = []): void
    {
        $message = sprintf($format, $quantity, $line->getCycle()?->getTradingPlan()?->getVehicle()?->getSymbol(), number_format((float) $limit, 2, ',', ' '));
        $this->tradeLogger->log($action, $message, $line, LogContext::WAITING, $this->today(), [
            'rank' => $line->getRank(),
            'quantity' => $quantity,
            'vehicleBuyLimit' => $limit,
        ] + $payload, LogOrigin::USER);
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0);
    }
}
