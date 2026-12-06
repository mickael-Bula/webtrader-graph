<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Repository\LogEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Entrée du journal métier.
 */
#[ORM\Entity(repositoryClass: LogEntryRepository::class)]
#[ORM\Table(name: 'log_entry')]
#[ORM\Index(name: 'idx_log_entry_portfolio_created', columns: ['portfolio_id', 'created_at'])]
#[ORM\Index(name: 'idx_log_entry_action', columns: ['action'])]
class LogEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Portfolio $portfolio = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?TradingPlan $tradingPlan = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Cycle $cycle = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Line $line = null;

    #[ORM\Column(length: 30, enumType: LogAction::class)]
    #[Assert\NotNull]
    private ?LogAction $action = null;

    #[ORM\Column(length: 20, enumType: LogContext::class, nullable: true)]
    private ?LogContext $context = null;

    #[ORM\Column(length: 10, enumType: LogOrigin::class)]
    private LogOrigin $origin = LogOrigin::WORKFLOW;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotNull]
    private ?string $message = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $payload = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $marketDate = null;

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

    public function setPortfolio(?Portfolio $portfolio): static
    {
        $this->portfolio = $portfolio;

        return $this;
    }

    public function getTradingPlan(): ?TradingPlan
    {
        return $this->tradingPlan;
    }

    public function setTradingPlan(?TradingPlan $tradingPlan): static
    {
        $this->tradingPlan = $tradingPlan;

        return $this;
    }

    public function getCycle(): ?Cycle
    {
        return $this->cycle;
    }

    public function setCycle(?Cycle $cycle): static
    {
        $this->cycle = $cycle;

        return $this;
    }

    public function getLine(): ?Line
    {
        return $this->line;
    }

    public function setLine(?Line $line): static
    {
        $this->line = $line;

        return $this;
    }

    public function getAction(): ?LogAction
    {
        return $this->action;
    }

    public function setAction(LogAction $action): static
    {
        $this->action = $action;

        return $this;
    }

    public function getContext(): ?LogContext
    {
        return $this->context;
    }

    public function setContext(?LogContext $context): static
    {
        $this->context = $context;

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

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(string $message): static
    {
        $this->message = $message;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPayload(): ?array
    {
        return $this->payload;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    public function setPayload(?array $payload): static
    {
        $this->payload = $payload;

        return $this;
    }

    public function getMarketDate(): ?\DateTimeImmutable
    {
        return $this->marketDate;
    }

    public function setMarketDate(?\DateTimeImmutable $marketDate): static
    {
        $this->marketDate = $marketDate;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
