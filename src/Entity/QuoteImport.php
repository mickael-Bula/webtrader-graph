<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ImportStatus;
use App\Repository\QuoteImportRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Trace d'un import de cotations.
 */
#[ORM\Entity(repositoryClass: QuoteImportRepository::class)]
#[ORM\Table(name: 'quote_import')]
#[ORM\Index(name: 'idx_quote_import_instrument_started', columns: ['instrument_id', 'started_at'])]
class QuoteImport
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Instrument $instrument = null;

    #[ORM\Column(length: 30, options: ['default' => 'yahoo'])]
    #[Assert\Length(max: 30)]
    private string $provider = 'yahoo';

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $requestedFrom = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $requestedTo = null;

    #[ORM\Column(length: 10, enumType: ImportStatus::class)]
    private ImportStatus $status = ImportStatus::RUNNING;

    #[ORM\Column(options: ['default' => 0])]
    private int $rowsUpserted = 0;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct()
    {
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getInstrument(): ?Instrument
    {
        return $this->instrument;
    }

    public function setInstrument(Instrument $instrument): static
    {
        $this->instrument = $instrument;

        return $this;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function setProvider(string $provider): static
    {
        $this->provider = $provider;

        return $this;
    }

    public function getRequestedFrom(): ?\DateTimeImmutable
    {
        return $this->requestedFrom;
    }

    public function setRequestedFrom(\DateTimeImmutable $requestedFrom): static
    {
        $this->requestedFrom = $requestedFrom;

        return $this;
    }

    public function getRequestedTo(): ?\DateTimeImmutable
    {
        return $this->requestedTo;
    }

    public function setRequestedTo(\DateTimeImmutable $requestedTo): static
    {
        $this->requestedTo = $requestedTo;

        return $this;
    }

    public function getStatus(): ImportStatus
    {
        return $this->status;
    }

    public function setStatus(ImportStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getRowsUpserted(): int
    {
        return $this->rowsUpserted;
    }

    public function setRowsUpserted(int $rowsUpserted): static
    {
        $this->rowsUpserted = $rowsUpserted;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): static
    {
        $this->error = $error;

        return $this;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?\DateTimeImmutable $finishedAt): static
    {
        $this->finishedAt = $finishedAt;

        return $this;
    }
}
