<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Enum\Phase;
use App\Strategy\Sale\SaleDecision;

/**
 * Vente attendue d'une ligne de trading quand elle atteindra sa cible.
 *
 * Le moteur détermine la phase au moment de la vente : la hausse jusqu'à la cible peut faire passer à la phase suivante.
 */
final readonly class ExpectedSale
{
    /**
     * @param SaleDecision $decision         Parts à vendre selon la phase courante
     * @param Phase        $phaseAtTarget    Phase du plan si le cours était à la cible, sans autre opération d'ici là
     * @param SaleDecision $decisionAtTarget Parts à vendre selon cette phase
     */
    public function __construct(
        public SaleDecision $decision,
        public Phase $phaseAtTarget,
        public SaleDecision $decisionAtTarget,
    ) {
    }

    /**
     * Indique si les parts à vendre ne seront plus les mêmes une fois la cible atteinte.
     */
    public function changesAtTarget(): bool
    {
        return $this->decision->soldQuantity !== $this->decisionAtTarget->soldQuantity
            || $this->decision->soldCoreQuantity !== $this->decisionAtTarget->soldCoreQuantity;
    }
}
