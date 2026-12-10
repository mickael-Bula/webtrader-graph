<?php

declare(strict_types=1);

namespace App\Broker;

use App\Entity\Line;
use App\Enum\BrokerOrderState;
use App\Enum\LineStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Détermine l'état d'un ordre d'achat chez le courtier à une date.
 */
final readonly class BrokerOrderStateResolver
{
    public function __construct(
        #[Autowire(param: 'app.order_renewal_notice_months')]
        private int $renewalNoticeMonths,
    ) {
    }

    /**
     * @return BrokerOrderState|null null si la ligne n'est pas, ou plus, un ordre à suivre chez le courtier
     */
    public function resolve(Line $line, \DateTimeImmutable $date): ?BrokerOrderState
    {
        if (LineStatus::CANCELLED === $line->getStatus()) {
            // Un ordre expiré a déjà disparu de chez le courtier : il n'y a plus rien à annuler
            return $line->isPlacedOn($date) ? BrokerOrderState::TO_CANCEL : null;
        }
        if (LineStatus::WAITING !== $line->getStatus()) {
            return null;
        }
        if (null === $line->getPlacedQuantity()) {
            return BrokerOrderState::TO_PLACE;
        }
        if (!$line->isPlacedOn($date)) {
            return BrokerOrderState::EXPIRED;
        }
        if ($line->differsFromPlacement()) {
            return BrokerOrderState::TO_MODIFY;
        }
        if ($this->isNearExpiry($line, $date)) {
            return BrokerOrderState::TO_RENEW;
        }

        return BrokerOrderState::UP_TO_DATE;
    }

    /**
     * Date à partir de laquelle un ordre saisi est à renouveler.
     */
    public function renewalDate(\DateTimeImmutable $expiresAt): \DateTimeImmutable
    {
        return $expiresAt->modify(sprintf('-%d months', $this->renewalNoticeMonths));
    }

    private function isNearExpiry(Line $line, \DateTimeImmutable $date): bool
    {
        $expiresAt = $line->getExpiresAt();

        return null !== $expiresAt && $date >= $this->renewalDate($expiresAt);
    }
}
