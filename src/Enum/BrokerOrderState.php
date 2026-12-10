<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * État d'un ordre d'achat chez le courtier, comparé à l'ordre calculé par la stratégie.
 */
enum BrokerOrderState: string
{
    /** Jamais confirmé : à passer chez le courtier */
    case TO_PLACE = 'to_place';

    /** Confirmé, mais recalculé depuis : limite ou quantité à modifier */
    case TO_MODIFY = 'to_modify';

    /** Confirmé, identique au calcul et encore valable longtemps */
    case UP_TO_DATE = 'up_to_date';

    /** Confirmé, mais sa validité approche de son terme : à saisir de nouveau avec une autre date */
    case TO_RENEW = 'to_renew';

    /** Validité dépassée : le courtier l'a supprimé, il est à saisir de nouveau */
    case EXPIRED = 'expired';

    /** Supprimé par la stratégie alors qu'il était saisi : à annuler chez le courtier */
    case TO_CANCEL = 'to_cancel';

    public function label(): string
    {
        return match ($this) {
            self::TO_PLACE => 'À saisir',
            self::TO_MODIFY => 'À modifier',
            self::UP_TO_DATE => 'À jour',
            self::TO_RENEW => 'À renouveler',
            self::EXPIRED => 'Expiré',
            self::TO_CANCEL => 'À annuler',
        };
    }

    /**
     * Indique si l'ordre demande une action chez le courtier.
     */
    public function requiresAction(): bool
    {
        return self::UP_TO_DATE !== $this;
    }

    /**
     * Indique si une nouvelle saisie règle l'action demandée.
     */
    public function isSettledByPlacement(): bool
    {
        return \in_array($this, [self::TO_PLACE, self::TO_MODIFY, self::TO_RENEW, self::EXPIRED], true);
    }
}
