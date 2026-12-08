<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\Phase;
use App\Repository\TradingPlanSnapshotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Valorisation quotidienne d'un plan.
 */
#[ORM\Entity(repositoryClass: TradingPlanSnapshotRepository::class)]
#[ORM\Table(name: 'trading_plan_snapshot')]
#[ORM\UniqueConstraint(name: 'uniq_trading_plan_snapshot_date', columns: ['trading_plan_id', 'snapshot_date'])]
#[UniqueEntity(fields: ['tradingPlan', 'snapshotDate'], message: 'Une valorisation existe déjà à cette date.')]
class TradingPlanSnapshot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?TradingPlan $tradingPlan = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $snapshotDate = null;

    /** Part du portefeuille allouée au plan ce jour-là : elle change à chaque ajout de véhicule */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    #[Assert\NotNull]
    private ?string $allocationPercent = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $exposureValue = null;

    /** Peut dépasser 100 */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2)]
    #[Assert\NotNull]
    private ?string $exposurePercent = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $unrealizedPnl = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $realizedPnlCumulative = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $coreValue = null;

    #[ORM\Column(type: Types::SMALLINT, enumType: Phase::class)]
    #[Assert\NotNull]
    private ?Phase $phase = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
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

    public function getSnapshotDate(): ?\DateTimeImmutable
    {
        return $this->snapshotDate;
    }

    public function setSnapshotDate(\DateTimeImmutable $snapshotDate): static
    {
        $this->snapshotDate = $snapshotDate;

        return $this;
    }

    public function getAllocationPercent(): ?string
    {
        return $this->allocationPercent;
    }

    public function setAllocationPercent(string $allocationPercent): static
    {
        $this->allocationPercent = $allocationPercent;

        return $this;
    }

    public function getExposureValue(): ?string
    {
        return $this->exposureValue;
    }

    public function setExposureValue(string $exposureValue): static
    {
        $this->exposureValue = $exposureValue;

        return $this;
    }

    public function getExposurePercent(): ?string
    {
        return $this->exposurePercent;
    }

    public function setExposurePercent(string $exposurePercent): static
    {
        $this->exposurePercent = $exposurePercent;

        return $this;
    }

    public function getUnrealizedPnl(): ?string
    {
        return $this->unrealizedPnl;
    }

    public function setUnrealizedPnl(string $unrealizedPnl): static
    {
        $this->unrealizedPnl = $unrealizedPnl;

        return $this;
    }

    public function getRealizedPnlCumulative(): ?string
    {
        return $this->realizedPnlCumulative;
    }

    public function setRealizedPnlCumulative(string $realizedPnlCumulative): static
    {
        $this->realizedPnlCumulative = $realizedPnlCumulative;

        return $this;
    }

    public function getCoreValue(): ?string
    {
        return $this->coreValue;
    }

    public function setCoreValue(string $coreValue): static
    {
        $this->coreValue = $coreValue;

        return $this;
    }

    public function getPhase(): ?Phase
    {
        return $this->phase;
    }

    public function setPhase(Phase $phase): static
    {
        $this->phase = $phase;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
