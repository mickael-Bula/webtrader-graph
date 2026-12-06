<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\Phase;
use App\Repository\PortfolioSnapshotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Valorisation quotidienne d'un portefeuille.
 */
#[ORM\Entity(repositoryClass: PortfolioSnapshotRepository::class)]
#[ORM\Table(name: 'portfolio_snapshot')]
#[ORM\UniqueConstraint(name: 'uniq_portfolio_snapshot_date', columns: ['portfolio_id', 'snapshot_date'])]
#[UniqueEntity(fields: ['portfolio', 'snapshotDate'], message: 'Une valorisation existe déjà à cette date.')]
class PortfolioSnapshot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Portfolio $portfolio = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $snapshotDate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $totalEquity = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $cashAmount = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\NotNull]
    private ?string $exposureValue = null;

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

    public function getPortfolio(): ?Portfolio
    {
        return $this->portfolio;
    }

    public function setPortfolio(Portfolio $portfolio): static
    {
        $this->portfolio = $portfolio;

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

    public function getTotalEquity(): ?string
    {
        return $this->totalEquity;
    }

    public function setTotalEquity(string $totalEquity): static
    {
        $this->totalEquity = $totalEquity;

        return $this;
    }

    public function getCashAmount(): ?string
    {
        return $this->cashAmount;
    }

    public function setCashAmount(string $cashAmount): static
    {
        $this->cashAmount = $cashAmount;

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
