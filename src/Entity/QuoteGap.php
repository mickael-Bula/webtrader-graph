<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\GapStatus;
use App\Repository\QuoteGapRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Séance attendue d'après le calendrier de la place, mais sans cours pour l'instrument.
 */
#[ORM\Entity(repositoryClass: QuoteGapRepository::class)]
#[ORM\Table(name: 'quote_gap')]
#[ORM\UniqueConstraint(name: 'uniq_quote_gap_instrument_date', columns: ['instrument_id', 'trading_date'])]
#[UniqueEntity(fields: ['instrument', 'tradingDate'], message: 'Cette séance manquante est déjà enregistrée.')]
class QuoteGap
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Instrument $instrument = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $tradingDate = null;

    #[ORM\Column(length: 10, enumType: GapStatus::class)]
    private GapStatus $status = GapStatus::OPEN;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $detectedAt;

    /** Date du comblement ou de l'abandon */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    /** Motif de l'abandon */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    public function __construct()
    {
        $this->detectedAt = new \DateTimeImmutable();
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

    public function getStatus(): GapStatus
    {
        return $this->status;
    }

    public function getDetectedAt(): \DateTimeImmutable
    {
        return $this->detectedAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    /**
     * Écarte la séance : elle ne sera plus retentée ni signalée.
     */
    public function ignore(string $note, \DateTimeImmutable $at): static
    {
        $this->status = GapStatus::IGNORED;
        $this->note = $note;
        $this->resolvedAt = $at;

        return $this;
    }
}
