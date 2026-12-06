<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ExecutionSide;
use App\Enum\LogOrigin;
use App\Enum\Phase;
use App\Repository\ExecutionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Achat ou vente, total ou partiel, d'une ligne.
 *
 * Source de vérité de la trésorerie, du PRU et des plus-values réalisées.
 */
#[ORM\Entity(repositoryClass: ExecutionRepository::class)]
#[ORM\Table(name: 'execution')]
#[ORM\Index(name: 'idx_execution_trade_date', columns: ['trade_date'])]
class Execution
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'executions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    private ?Line $line = null;

    #[ORM\Column(length: 4, enumType: ExecutionSide::class)]
    #[Assert\NotNull]
    private ?ExecutionSide $side = null;

    /** Date de la cotation ayant déclenché l'ordre */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $tradeDate = null;

    #[ORM\Column]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?int $quantity = null;

    /** Prix unitaire du véhicule */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $price = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2, options: ['default' => '0.00'])]
    #[Assert\PositiveOrZero]
    private string $fees = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    #[Assert\Positive]
    private ?string $underlyingPrice = null;

    /** PRU global avant la vente */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $pruBefore = null;

    /** Plus-value réalisée (ventes uniquement) */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2, nullable: true)]
    private ?string $realizedPnl = null;

    #[ORM\Column(type: Types::SMALLINT, enumType: Phase::class, nullable: true)]
    private ?Phase $phase = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, nullable: true)]
    private ?string $exposureBefore = null;

    #[ORM\Column(length: 10, enumType: LogOrigin::class)]
    private LogOrigin $origin = LogOrigin::WORKFLOW;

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

    public function getLine(): ?Line
    {
        return $this->line;
    }

    public function setLine(Line $line): static
    {
        $this->line = $line;

        return $this;
    }

    public function getSide(): ?ExecutionSide
    {
        return $this->side;
    }

    public function setSide(ExecutionSide $side): static
    {
        $this->side = $side;

        return $this;
    }

    public function getTradeDate(): ?\DateTimeImmutable
    {
        return $this->tradeDate;
    }

    public function setTradeDate(\DateTimeImmutable $tradeDate): static
    {
        $this->tradeDate = $tradeDate;

        return $this;
    }

    public function getQuantity(): ?int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): static
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function getPrice(): ?string
    {
        return $this->price;
    }

    public function setPrice(string $price): static
    {
        $this->price = $price;

        return $this;
    }

    public function getFees(): string
    {
        return $this->fees;
    }

    public function setFees(string $fees): static
    {
        $this->fees = $fees;

        return $this;
    }

    public function getUnderlyingPrice(): ?string
    {
        return $this->underlyingPrice;
    }

    public function setUnderlyingPrice(?string $underlyingPrice): static
    {
        $this->underlyingPrice = $underlyingPrice;

        return $this;
    }

    public function getPruBefore(): ?string
    {
        return $this->pruBefore;
    }

    public function setPruBefore(?string $pruBefore): static
    {
        $this->pruBefore = $pruBefore;

        return $this;
    }

    public function getRealizedPnl(): ?string
    {
        return $this->realizedPnl;
    }

    public function setRealizedPnl(?string $realizedPnl): static
    {
        $this->realizedPnl = $realizedPnl;

        return $this;
    }

    public function getPhase(): ?Phase
    {
        return $this->phase;
    }

    public function setPhase(?Phase $phase): static
    {
        $this->phase = $phase;

        return $this;
    }

    public function getExposureBefore(): ?string
    {
        return $this->exposureBefore;
    }

    public function setExposureBefore(?string $exposureBefore): static
    {
        $this->exposureBefore = $exposureBefore;

        return $this;
    }

    public function getOrigin(): LogOrigin
    {
        return $this->origin;
    }

    public function setOrigin(LogOrigin $origin): static
    {
        $this->origin = $origin;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
