<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\QuoteSource;
use App\Repository\QuoteRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Cotation journalière d'un instrument.
 */
#[ORM\Entity(repositoryClass: QuoteRepository::class)]
#[ORM\Table(name: 'quote')]
#[ORM\UniqueConstraint(name: 'uniq_quote_instrument_date', columns: ['instrument_id', 'trading_date'])]
#[UniqueEntity(fields: ['instrument', 'tradingDate'], message: 'Une cotation existe déjà à cette date.')]
class Quote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Instrument $instrument = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $tradingDate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $open = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $high = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $low = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    #[Assert\Positive]
    #[Assert\NotNull]
    private ?string $close = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $adjClose = null;

    /** Non renseigné pour les indices */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $volume = null;

    #[ORM\Column(length: 20, enumType: QuoteSource::class, options: ['default' => 'yahoo'])]
    private QuoteSource $source = QuoteSource::YAHOO;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $importedAt;

    public function __construct()
    {
        $this->importedAt = new \DateTimeImmutable();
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

    public function getTradingDate(): ?\DateTimeImmutable
    {
        return $this->tradingDate;
    }

    public function setTradingDate(\DateTimeImmutable $tradingDate): static
    {
        $this->tradingDate = $tradingDate;

        return $this;
    }

    public function getOpen(): ?string
    {
        return $this->open;
    }

    public function setOpen(string $open): static
    {
        $this->open = $open;

        return $this;
    }

    public function getHigh(): ?string
    {
        return $this->high;
    }

    public function setHigh(string $high): static
    {
        $this->high = $high;

        return $this;
    }

    public function getLow(): ?string
    {
        return $this->low;
    }

    public function setLow(string $low): static
    {
        $this->low = $low;

        return $this;
    }

    public function getClose(): ?string
    {
        return $this->close;
    }

    public function setClose(string $close): static
    {
        $this->close = $close;

        return $this;
    }

    public function getAdjClose(): ?string
    {
        return $this->adjClose;
    }

    public function setAdjClose(?string $adjClose): static
    {
        $this->adjClose = $adjClose;

        return $this;
    }

    public function getVolume(): ?int
    {
        return $this->volume;
    }

    public function setVolume(?int $volume): static
    {
        $this->volume = $volume;

        return $this;
    }

    public function getSource(): QuoteSource
    {
        return $this->source;
    }

    public function setSource(QuoteSource $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getImportedAt(): \DateTimeImmutable
    {
        return $this->importedAt;
    }

    public function setImportedAt(\DateTimeImmutable $importedAt): static
    {
        $this->importedAt = $importedAt;

        return $this;
    }
}
