<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\InstrumentType;
use App\Repository\InstrumentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Indice ou véhicule d'investissement coté (^FCHI, LVC.PA...).
 */
#[ORM\Entity(repositoryClass: InstrumentRepository::class)]
#[ORM\Table(name: 'instrument')]
#[ORM\UniqueConstraint(name: 'uniq_instrument_symbol', columns: ['symbol'])]
#[ORM\UniqueConstraint(name: 'uniq_instrument_isin', columns: ['isin'])]
#[UniqueEntity(fields: ['symbol'], message: 'Cet instrument existe déjà.')]
class Instrument
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Symbole Yahoo Finance */
    #[ORM\Column(length: 20)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 20)]
    private ?string $symbol = null;

    #[ORM\Column(length: 12, nullable: true, options: ['fixed' => true])]
    #[Assert\Isin]
    #[Assert\Length(exactly: 12)]
    private ?string $isin = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 150)]
    private ?string $name = null;

    #[ORM\Column(length: 10, enumType: InstrumentType::class)]
    #[Assert\NotNull]
    private ?InstrumentType $type = null;

    #[ORM\Column(length: 3, options: ['fixed' => true, 'default' => 'EUR'])]
    #[Assert\Currency]
    private string $currency = 'EUR';

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Length(max: 20)]
    private ?string $exchange = null;

    #[ORM\Column(length: 64, options: ['default' => 'Europe/Paris'])]
    #[Assert\Timezone]
    #[Assert\Length(max: 64)]
    private string $exchangeTimezone = 'Europe/Paris';

    #[ORM\Column(type: Types::DECIMAL, precision: 4, scale: 2, options: ['default' => '1.00'])]
    #[Assert\Positive]
    private string $leverage = '1.00';

    /** Sous-jacent suivi par le véhicule (LVC.PA → ^FCHI) */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?Instrument $underlying = null;

    /** Seuls les instruments actifs sont importés */
    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    /** Point de départ de l'import initial */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $firstQuoteDate = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSymbol(): ?string
    {
        return $this->symbol;
    }

    public function setSymbol(string $symbol): static
    {
        $this->symbol = $symbol;

        return $this;
    }

    public function getIsin(): ?string
    {
        return $this->isin;
    }

    public function setIsin(?string $isin): static
    {
        $this->isin = $isin;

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

    public function getType(): ?InstrumentType
    {
        return $this->type;
    }

    public function setType(InstrumentType $type): static
    {
        $this->type = $type;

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

    public function getExchange(): ?string
    {
        return $this->exchange;
    }

    public function setExchange(?string $exchange): static
    {
        $this->exchange = $exchange;

        return $this;
    }

    public function getExchangeTimezone(): string
    {
        return $this->exchangeTimezone;
    }

    public function setExchangeTimezone(string $exchangeTimezone): static
    {
        $this->exchangeTimezone = $exchangeTimezone;

        return $this;
    }

    public function getLeverage(): string
    {
        return $this->leverage;
    }

    public function setLeverage(string $leverage): static
    {
        $this->leverage = $leverage;

        return $this;
    }

    public function getUnderlying(): ?Instrument
    {
        return $this->underlying;
    }

    public function setUnderlying(?Instrument $underlying): static
    {
        $this->underlying = $underlying;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getFirstQuoteDate(): ?\DateTimeImmutable
    {
        return $this->firstQuoteDate;
    }

    public function setFirstQuoteDate(?\DateTimeImmutable $firstQuoteDate): static
    {
        $this->firstQuoteDate = $firstQuoteDate;

        return $this;
    }

    #[Assert\Callback]
    public function validateUnderlying(ExecutionContextInterface $context): void
    {
        if ($this === $this->underlying) {
            $context->buildViolation('Un instrument ne peut pas être son propre sous-jacent.')
                ->atPath('underlying')
                ->addViolation();
        }
    }
}
