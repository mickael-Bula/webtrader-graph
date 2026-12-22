<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\LineStatus;
use App\Repository\LineRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ligne d'achat d'un cycle (rang 1 à n), ou ligne CORE issue d'un reliquat.
 */
#[ORM\Entity(repositoryClass: LineRepository::class)]
#[ORM\Table(name: 'line')]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_line_cycle_rank', columns: ['cycle_id', 'rank'])]
#[ORM\Index(name: 'idx_line_cycle_status', columns: ['cycle_id', 'status'])]
#[ORM\Index(name: 'idx_line_core_running', columns: ['cycle_id'], options: ['where' => "(((status)::text = 'running'::text) AND is_core)"])]
class Line
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    private ?Cycle $cycle = null;

    /** null pour une ligne CORE issue d'un reliquat */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    #[Assert\Positive]
    private ?int $rank = null;

    /** Ligne de trading dont provient le reliquat CORE */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?Line $parentLine = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $isCore = false;

    #[ORM\Column(length: 10, enumType: LineStatus::class)]
    private LineStatus $status = LineStatus::WAITING;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $underlyingBuyLimit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $vehicleBuyLimit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $underlyingSellTarget = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $vehicleSellTarget = null;

    #[ORM\Column(options: ['default' => 0])]
    #[Assert\PositiveOrZero]
    private int $initialQuantity = 0;

    /** Quantité restante */
    #[ORM\Column(options: ['default' => 0])]
    #[Assert\PositiveOrZero]
    private int $quantity = 0;

    #[ORM\Column(options: ['default' => 0])]
    #[Assert\PositiveOrZero]
    private int $soldQuantity = 0;

    /** Limite de l'ordre d'achat saisi chez le courtier ; null tant que la saisie n'a pas été confirmée */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $placedVehicleLimit = null;

    /** Quantité de l'ordre d'achat saisi chez le courtier */
    #[ORM\Column(nullable: true)]
    #[Assert\Positive]
    private ?int $placedQuantity = null;

    /** Dernier jour de validité de l'ordre saisi chez le courtier, qui le supprime ensuite */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, Execution> */
    #[ORM\OneToMany(targetEntity: Execution::class, mappedBy: 'line', cascade: ['persist'])]
    #[ORM\OrderBy(['tradeDate' => \SortDirection::Ascending])]
    private Collection $executions;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->executions = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCycle(): ?Cycle
    {
        return $this->cycle;
    }

    public function setCycle(Cycle $cycle): static
    {
        $this->cycle = $cycle;

        return $this;
    }

    public function getRank(): ?int
    {
        return $this->rank;
    }

    public function setRank(?int $rank): static
    {
        $this->rank = $rank;

        return $this;
    }

    public function getParentLine(): ?Line
    {
        return $this->parentLine;
    }

    public function setParentLine(?Line $parentLine): static
    {
        $this->parentLine = $parentLine;

        return $this;
    }

    public function isCore(): bool
    {
        return $this->isCore;
    }

    public function setIsCore(bool $isCore): static
    {
        $this->isCore = $isCore;

        return $this;
    }

    public function getStatus(): LineStatus
    {
        return $this->status;
    }

    public function setStatus(LineStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getUnderlyingBuyLimit(): ?string
    {
        return $this->underlyingBuyLimit;
    }

    public function setUnderlyingBuyLimit(string $underlyingBuyLimit): static
    {
        $this->underlyingBuyLimit = $underlyingBuyLimit;

        return $this;
    }

    public function getVehicleBuyLimit(): ?string
    {
        return $this->vehicleBuyLimit;
    }

    public function setVehicleBuyLimit(?string $vehicleBuyLimit): static
    {
        $this->vehicleBuyLimit = $vehicleBuyLimit;

        return $this;
    }

    public function getUnderlyingSellTarget(): ?string
    {
        return $this->underlyingSellTarget;
    }

    public function setUnderlyingSellTarget(?string $underlyingSellTarget): static
    {
        $this->underlyingSellTarget = $underlyingSellTarget;

        return $this;
    }

    public function getVehicleSellTarget(): ?string
    {
        return $this->vehicleSellTarget;
    }

    public function setVehicleSellTarget(?string $vehicleSellTarget): static
    {
        $this->vehicleSellTarget = $vehicleSellTarget;

        return $this;
    }

    public function getInitialQuantity(): int
    {
        return $this->initialQuantity;
    }

    public function setInitialQuantity(int $initialQuantity): static
    {
        $this->initialQuantity = $initialQuantity;

        return $this;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): static
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function getSoldQuantity(): int
    {
        return $this->soldQuantity;
    }

    public function setSoldQuantity(int $soldQuantity): static
    {
        $this->soldQuantity = $soldQuantity;

        return $this;
    }

    public function getPlacedVehicleLimit(): ?string
    {
        return $this->placedVehicleLimit;
    }

    public function getPlacedQuantity(): ?int
    {
        return $this->placedQuantity;
    }

    /**
     * Enregistre l'ordre saisi chez le courtier : la limite et la quantité actuelles, valables jusqu'à une date.
     */
    public function markPlaced(\DateTimeImmutable $expiresAt): static
    {
        $this->placedVehicleLimit = $this->vehicleBuyLimit;
        $this->placedQuantity = $this->initialQuantity;
        $this->expiresAt = $expiresAt;

        return $this;
    }

    /**
     * Oublie l'ordre saisi chez le courtier, une fois son annulation confirmée.
     */
    public function clearPlacement(): static
    {
        $this->placedVehicleLimit = null;
        $this->placedQuantity = null;
        $this->expiresAt = null;

        return $this;
    }

    /**
     * Indique si un ordre saisi chez le courtier y existe encore à une date, c'est-à-dire s'il n'a pas expiré.
     */
    public function isPlacedOn(\DateTimeImmutable $date): bool
    {
        return null !== $this->placedQuantity && (null === $this->expiresAt || $date <= $this->expiresAt);
    }

    /**
     * Indique si l'ordre saisi diffère de l'ordre calculé, en limite ou en quantité.
     */
    public function differsFromPlacement(): bool
    {
        return (float) $this->placedVehicleLimit !== (float) $this->vehicleBuyLimit || $this->placedQuantity !== $this->initialQuantity;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @return Collection<int, Execution>
     */
    public function getExecutions(): Collection
    {
        return $this->executions;
    }

    public function addExecution(Execution $execution): static
    {
        if (!$this->executions->contains($execution)) {
            $this->executions->add($execution);
            $execution->setLine($this);
        }

        return $this;
    }
}
