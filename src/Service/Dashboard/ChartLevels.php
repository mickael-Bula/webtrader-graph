<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

use App\Entity\Cycle;
use App\Entity\Instrument;
use App\Enum\CycleStatus;

/**
 * Niveaux de la stratégie à tracer sur les graphiques, pour chaque mode d'affichage et chaque symbole.
 *
 * Les niveaux en points du sous-jacent vont sur son graphique, ceux en euros sur celui du véhicule. Les lignes CORE ne
 * sont pas tracées : le PRU fiscal les résume.
 */
final readonly class ChartLevels implements \JsonSerializable
{
    /** Point de départ : plus haut d'un cycle, achat d'une position */
    public const REFERENCE = 'reference';

    /** Niveau qui déclenche un ordre : seuil d'achat, cible de revente */
    public const TRIGGER = 'trigger';

    /** PRU fiscal du plan */
    public const PRU = 'pru';

    public function __construct(
        private Dashboard $dashboard,
    ) {
    }

    /**
     * @return array{pending: array<string, list<array{price: float, title: string, style: string}>>, held: array<string, list<array{price: float, title: string, style: string}>>}
     */
    public function jsonSerialize(): array
    {
        return ['pending' => $this->pending(), 'held' => $this->held()];
    }

    /**
     * Mode « Ordres en attente » : plus haut du prochain cycle et ordres d'achat en attente.
     *
     * @return array<string, list<array{price: float, title: string, style: string}>>
     */
    private function pending(): array
    {
        $levels = new LevelCollector();
        $nextCycle = $this->nextCycle();
        if (null !== $nextCycle) {
            $levels->add($this->underlyingSymbol(), $nextCycle->getReferenceHigh(), 'Plus haut', self::REFERENCE);
        }
        foreach ($this->dashboard->pendingOrders as $order) {
            $title = $this->rankTitle('+', $order->getRank());
            $levels->add($this->underlyingSymbol(), $order->getUnderlyingBuyLimit(), $title, self::TRIGGER);
            $levels->add($this->vehicleSymbol(), $order->getVehicleBuyLimit(), $title, self::TRIGGER);
        }
        $this->addPru($levels);

        return $levels->all();
    }

    /**
     * Mode « Positions en cours » : achat et cible des lignes de trading.
     *
     * @return array<string, list<array{price: float, title: string, style: string}>>
     */
    private function held(): array
    {
        $levels = new LevelCollector();
        foreach ($this->dashboard->tradingLines as $held) {
            $rank = $held->line->getRank();
            $levels->add($this->underlyingSymbol(), $held->line->getUnderlyingBuyLimit(), $this->rankTitle('+', $rank), self::REFERENCE);
            $levels->add($this->vehicleSymbol(), $held->buyPrice, $this->rankTitle('+', $rank), self::REFERENCE);
            $levels->add($this->vehicleSymbol(), $held->line->getVehicleSellTarget(), $this->rankTitle('-', $rank), self::TRIGGER);
        }
        $this->addPru($levels);

        return $levels->all();
    }

    private function addPru(LevelCollector $levels): void
    {
        $valuation = $this->dashboard->valuation;
        if ($valuation->quantity > 0) {
            $levels->add($this->vehicleSymbol(), $valuation->pru, 'PRU', self::PRU);
        }
    }

    private function nextCycle(): ?Cycle
    {
        foreach ($this->dashboard->plan->getCycles() as $cycle) {
            if (CycleStatus::WAITING === $cycle->getStatus()) {
                return $cycle;
            }
        }

        return null;
    }

    /**
     * Libellé court (« +R1 » : achat, « -R1 » : cible), pour masquer le moins possible les dernières bougies.
     */
    private function rankTitle(string $sign, ?int $rank): string
    {
        return null === $rank ? $sign : sprintf('%sR%d', $sign, $rank);
    }

    private function vehicleSymbol(): string
    {
        return $this->vehicle()->getSymbol() ?? throw new \LogicException("Le véhicule du plan n'a pas de symbole.");
    }

    /**
     * Un véhicule sans sous-jacent déclaré est son propre sous-jacent.
     */
    private function underlyingSymbol(): string
    {
        $vehicle = $this->vehicle();

        return ($vehicle->getUnderlying() ?? $vehicle)->getSymbol() ?? throw new \LogicException("Le sous-jacent du plan n'a pas de symbole.");
    }

    private function vehicle(): Instrument
    {
        return $this->dashboard->plan->getVehicle() ?? throw new \LogicException("Le plan n'a pas de véhicule.");
    }
}
