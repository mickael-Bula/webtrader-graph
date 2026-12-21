<?php

declare(strict_types=1);

namespace App\Simulation;

use App\Enum\CycleStatus;

/**
 * Cycle d'achat d'une simulation, tenu en mémoire : équivalent de l'entité Cycle, réduit à ce dont le moteur a besoin.
 *
 * Les propriétés sont publiques et modifiables : l'objet ne sort pas du simulateur.
 */
final class SimulatedCycle
{
    public CycleStatus $status = CycleStatus::WAITING;

    public ?\DateTimeImmutable $triggeredOn = null;

    /** @var list<SimulatedLine> Lignes par ordre de création */
    private array $lines = [];

    /**
     * @param int   $sequence      Ordre de création, qui remplace l'identifiant en base
     * @param float $referenceHigh Plus haut du sous-jacent à partir duquel les seuils sont calculés
     * @param float $entrypoint    Seuil de la première ligne
     */
    public function __construct(
        public readonly int $sequence,
        public float $referenceHigh,
        public float $entrypoint,
    ) {
    }

    /**
     * @return list<SimulatedLine>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function addLine(SimulatedLine $line): void
    {
        $this->lines[] = $line;
    }

    public function removeLine(SimulatedLine $line): void
    {
        $this->lines = array_values(array_filter($this->lines, static fn (SimulatedLine $kept): bool => $kept !== $line));
    }
}
