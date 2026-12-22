<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\CycleOrigin;
use App\Enum\CycleStatus;
use App\Repository\CycleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Cycle d'achat (l'« entrypoint » de la stratégie) regroupant jusqu'à trois lignes.
 *
 * Attention : la base n'accepte qu'un cycle workflow en attente et qu'un cycle actif par plan.
 * Doctrine exécutant les INSERT avant les UPDATE, il faut appeler flush() après avoir changé
 * l'état de l'ancien cycle et avant de persister le nouveau (dans une même transaction).
 */
#[ORM\Entity(repositoryClass: CycleRepository::class)]
#[ORM\Table(name: 'cycle')]
#[ORM\UniqueConstraint(name: 'uniq_cycle_waiting_workflow', columns: ['trading_plan_id'], options: ['where' => "(((status)::text = 'waiting'::text) AND ((origin)::text = 'workflow'::text))"])]
#[ORM\UniqueConstraint(name: 'uniq_cycle_active', columns: ['trading_plan_id'], options: ['where' => '(is_active = true)'])]
#[ORM\Index(name: 'idx_cycle_plan_status', columns: ['trading_plan_id', 'status'])]
class Cycle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'cycles')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?TradingPlan $tradingPlan = null;

    /** Prix du sous-jacent pour la ligne de rang 1 */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $entrypoint = null;

    /** Plus haut servant de base à la grille */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $referenceHigh = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $referenceHighVehicle = null;

    #[ORM\Column(length: 10, enumType: CycleStatus::class)]
    private CycleStatus $status = CycleStatus::WAITING;

    #[ORM\Column(length: 10, enumType: CycleOrigin::class)]
    private CycleOrigin $origin = CycleOrigin::WORKFLOW;

    /** À passer à false pour un cycle manuel, sauf si la case est cochée */
    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $triggeredOn = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedOn = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Line> */
    #[ORM\OneToMany(targetEntity: Line::class, mappedBy: 'cycle', cascade: ['persist'])]
    #[ORM\OrderBy(['rank' => \SortDirection::Ascending])]
    private Collection $lines;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->lines = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTradingPlan(): ?TradingPlan
    {
        return $this->tradingPlan;
    }

    public function setTradingPlan(TradingPlan $tradingPlan): static
    {
        $this->tradingPlan = $tradingPlan;

        return $this;
    }

    public function getEntrypoint(): ?string
    {
        return $this->entrypoint;
    }

    public function setEntrypoint(string $entrypoint): static
    {
        $this->entrypoint = $entrypoint;

        return $this;
    }

    public function getReferenceHigh(): ?string
    {
        return $this->referenceHigh;
    }

    public function setReferenceHigh(string $referenceHigh): static
    {
        $this->referenceHigh = $referenceHigh;

        return $this;
    }

    public function getReferenceHighVehicle(): ?string
    {
        return $this->referenceHighVehicle;
    }

    public function setReferenceHighVehicle(?string $referenceHighVehicle): static
    {
        $this->referenceHighVehicle = $referenceHighVehicle;

        return $this;
    }

    public function getStatus(): CycleStatus
    {
        return $this->status;
    }

    public function setStatus(CycleStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getOrigin(): CycleOrigin
    {
        return $this->origin;
    }

    public function setOrigin(CycleOrigin $origin): static
    {
        $this->origin = $origin;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getTriggeredOn(): ?\DateTimeImmutable
    {
        return $this->triggeredOn;
    }

    public function setTriggeredOn(?\DateTimeImmutable $triggeredOn): static
    {
        $this->triggeredOn = $triggeredOn;

        return $this;
    }

    public function getClosedOn(): ?\DateTimeImmutable
    {
        return $this->closedOn;
    }

    public function setClosedOn(?\DateTimeImmutable $closedOn): static
    {
        $this->closedOn = $closedOn;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return Collection<int, Line>
     */
    public function getLines(): Collection
    {
        return $this->lines;
    }

    public function addLine(Line $line): static
    {
        if (!$this->lines->contains($line)) {
            $this->lines->add($line);
            $line->setCycle($this);
        }

        return $this;
    }

    public function removeLine(Line $line): static
    {
        $this->lines->removeElement($line);

        return $this;
    }
}
