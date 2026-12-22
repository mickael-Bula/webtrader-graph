<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AccountType;
use App\Repository\PortfolioRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Compte d'investissement.
 *
 * La trésorerie, l'equity et l'exposition sont calculées à partir des exécutions
 * et des mouvements de trésorerie : elles ne sont pas stockées ici.
 */
#[ORM\Entity(repositoryClass: PortfolioRepository::class)]
#[ORM\Table(name: 'portfolio')]
#[ORM\UniqueConstraint(name: 'uniq_portfolio_owner_name', columns: ['owner_id', 'name'])]
#[UniqueEntity(fields: ['owner', 'name'], message: 'Un portefeuille porte déjà ce nom.')]
class Portfolio
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'portfolios')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?User $owner = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private ?string $name = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $initialCapital = null;

    #[ORM\Column(length: 3, options: ['fixed' => true, 'default' => 'EUR'])]
    #[Assert\Currency]
    private string $currency = 'EUR';

    #[ORM\Column(length: 20, enumType: AccountType::class)]
    #[Assert\NotNull]
    private ?AccountType $accountType = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, CashMovement> */
    #[ORM\OneToMany(targetEntity: CashMovement::class, mappedBy: 'portfolio', cascade: ['persist'])]
    #[ORM\OrderBy(['valueDate' => \SortDirection::Ascending])]
    private Collection $cashMovements;

    /** @var Collection<int, TradingPlan> */
    #[ORM\OneToMany(targetEntity: TradingPlan::class, mappedBy: 'portfolio', cascade: ['persist'])]
    private Collection $tradingPlans;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->cashMovements = new ArrayCollection();
        $this->tradingPlans = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getInitialCapital(): ?string
    {
        return $this->initialCapital;
    }

    public function setInitialCapital(string $initialCapital): static
    {
        $this->initialCapital = $initialCapital;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getAccountType(): ?AccountType
    {
        return $this->accountType;
    }

    public function setAccountType(AccountType $accountType): static
    {
        $this->accountType = $accountType;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return Collection<int, CashMovement>
     */
    public function getCashMovements(): Collection
    {
        return $this->cashMovements;
    }

    public function addCashMovement(CashMovement $cashMovement): static
    {
        if (!$this->cashMovements->contains($cashMovement)) {
            $this->cashMovements->add($cashMovement);
            $cashMovement->setPortfolio($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, TradingPlan>
     */
    public function getTradingPlans(): Collection
    {
        return $this->tradingPlans;
    }

    public function addTradingPlan(TradingPlan $tradingPlan): static
    {
        if (!$this->tradingPlans->contains($tradingPlan)) {
            $this->tradingPlans->add($tradingPlan);
            $tradingPlan->setPortfolio($this);
        }

        return $this;
    }
}
