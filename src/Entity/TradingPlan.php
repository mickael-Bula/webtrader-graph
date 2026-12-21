<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\CycleStatus;
use App\Enum\PositionSizing;
use App\Repository\TradingPlanRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Paramètres et état courant de la stratégie pour un véhicule d'un portefeuille.
 */
#[ORM\Entity(repositoryClass: TradingPlanRepository::class)]
#[ORM\Table(name: 'trading_plan')]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_trading_plan_portfolio_vehicle', columns: ['portfolio_id', 'vehicle_id'])]
#[UniqueEntity(fields: ['portfolio', 'vehicle'], message: 'Ce véhicule est déjà utilisé dans ce portefeuille.')]
class TradingPlan
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'tradingPlans')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Portfolio $portfolio = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    private ?Instrument $vehicle = null;

    /** Part du portefeuille allouée au plan (%) */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '100.00'])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(100)]
    private string $allocationPercent = '100.00';

    /** Palier entre deux lignes (%) */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 2])]
    #[Assert\Choice(choices: [1, 2, 3])]
    private int $spread = 2;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 3])]
    #[Assert\Range(min: 1, max: 10)]
    private int $linesPerCycle = 3;

    /** Manière de fixer la taille d'une ligne : montant fixe ou pourcentage du portefeuille */
    #[ORM\Column(length: 10, enumType: PositionSizing::class, options: ['default' => 'fixed'])]
    private PositionSizing $positionSizing = PositionSizing::FIXED;

    /** Montant alloué à une ligne (€), obligatoire en mode fixe ; conservé en mode pourcentage pour pouvoir y revenir */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2, nullable: true)]
    #[Assert\Positive]
    #[Assert\When(
        expression: 'this.getPositionSizing() === enum("App\\\\Enum\\\\PositionSizing::FIXED")',
        constraints: [new Assert\NotNull(message: "Le montant d'une ligne est obligatoire en mode fixe.")],
    )]
    private ?string $positionSize = null;

    /** Taille d'une ligne en mode pourcentage (%), rapportée à la part du portefeuille allouée au plan */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '5.00'])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(100)]
    private string $positionSizePercent = '5.00';

    /** Objectif de revente avant levier (%) : 10 % donnent une cible à +20 % sur un véhicule de levier 2 */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '10.00'])]
    #[Assert\Positive]
    private string $sellTargetPercent = '10.00';

    /** Part CORE visée (%) */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '25.00'])]
    #[Assert\Range(min: 0, max: 100)]
    private string $coreTargetPercent = '25.00';

    /** @var list<int> Seuils d'exposition des phases 2, 3 et 4 (%) */
    #[ORM\Column(type: Types::JSONB)]
    #[Assert\Count(exactly: 3)]
    private array $phaseThresholds = [25, 50, 75];

    /** Plus haut local du sous-jacent */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $upperRange = null;

    /** Plus haut du véhicule le même jour */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $upperRangeVehicle = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $buyLimit = null;

    /** Dernier jour de cotation traité par le moteur */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastProcessedDate = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isEnabled = true;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    /** @var Collection<int, Cycle> */
    #[ORM\OneToMany(targetEntity: Cycle::class, mappedBy: 'tradingPlan', cascade: ['persist'])]
    private Collection $cycles;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->cycles = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPortfolio(): ?Portfolio
    {
        return $this->portfolio;
    }

    public function setPortfolio(Portfolio $portfolio): static
    {
        $this->portfolio = $portfolio;

        return $this;
    }

    public function getVehicle(): ?Instrument
    {
        return $this->vehicle;
    }

    public function setVehicle(Instrument $vehicle): static
    {
        $this->vehicle = $vehicle;

        return $this;
    }

    public function getAllocationPercent(): string
    {
        return $this->allocationPercent;
    }

    public function setAllocationPercent(string $allocationPercent): static
    {
        $this->allocationPercent = $allocationPercent;

        return $this;
    }

    public function getSpread(): int
    {
        return $this->spread;
    }

    public function setSpread(int $spread): static
    {
        $this->spread = $spread;

        return $this;
    }

    public function getLinesPerCycle(): int
    {
        return $this->linesPerCycle;
    }

    public function setLinesPerCycle(int $linesPerCycle): static
    {
        $this->linesPerCycle = $linesPerCycle;

        return $this;
    }

    public function getPositionSize(): ?string
    {
        return $this->positionSize;
    }

    public function setPositionSize(?string $positionSize): static
    {
        $this->positionSize = $positionSize;

        return $this;
    }

    public function getPositionSizing(): PositionSizing
    {
        return $this->positionSizing;
    }

    public function setPositionSizing(PositionSizing $positionSizing): static
    {
        $this->positionSizing = $positionSizing;

        return $this;
    }

    public function getPositionSizePercent(): string
    {
        return $this->positionSizePercent;
    }

    public function setPositionSizePercent(string $positionSizePercent): static
    {
        $this->positionSizePercent = $positionSizePercent;

        return $this;
    }

    public function getSellTargetPercent(): string
    {
        return $this->sellTargetPercent;
    }

    public function setSellTargetPercent(string $sellTargetPercent): static
    {
        $this->sellTargetPercent = $sellTargetPercent;

        return $this;
    }

    public function getCoreTargetPercent(): string
    {
        return $this->coreTargetPercent;
    }

    public function setCoreTargetPercent(string $coreTargetPercent): static
    {
        $this->coreTargetPercent = $coreTargetPercent;

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getPhaseThresholds(): array
    {
        return $this->phaseThresholds;
    }

    /**
     * @param list<int> $phaseThresholds
     */
    public function setPhaseThresholds(array $phaseThresholds): static
    {
        $this->phaseThresholds = $phaseThresholds;

        return $this;
    }

    public function getUpperRange(): ?string
    {
        return $this->upperRange;
    }

    public function setUpperRange(?string $upperRange): static
    {
        $this->upperRange = $upperRange;

        return $this;
    }

    public function getUpperRangeVehicle(): ?string
    {
        return $this->upperRangeVehicle;
    }

    public function setUpperRangeVehicle(?string $upperRangeVehicle): static
    {
        $this->upperRangeVehicle = $upperRangeVehicle;

        return $this;
    }

    public function getBuyLimit(): ?string
    {
        return $this->buyLimit;
    }

    public function setBuyLimit(?string $buyLimit): static
    {
        $this->buyLimit = $buyLimit;

        return $this;
    }

    public function getLastProcessedDate(): ?\DateTimeImmutable
    {
        return $this->lastProcessedDate;
    }

    public function setLastProcessedDate(?\DateTimeImmutable $lastProcessedDate): static
    {
        $this->lastProcessedDate = $lastProcessedDate;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    public function setIsEnabled(bool $isEnabled): static
    {
        $this->isEnabled = $isEnabled;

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

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Indique si un achat a déjà eu lieu : au moins un cycle n'est plus en attente.
     */
    public function hasStarted(): bool
    {
        return $this->cycles->exists(static fn (int $key, Cycle $cycle): bool => CycleStatus::WAITING !== $cycle->getStatus());
    }

    /**
     * @return Collection<int, Cycle>
     */
    public function getCycles(): Collection
    {
        return $this->cycles;
    }

    public function addCycle(Cycle $cycle): static
    {
        if (!$this->cycles->contains($cycle)) {
            $this->cycles->add($cycle);
            $cycle->setTradingPlan($this);
        }

        return $this;
    }

    public function removeCycle(Cycle $cycle): static
    {
        $this->cycles->removeElement($cycle);

        return $this;
    }
}
