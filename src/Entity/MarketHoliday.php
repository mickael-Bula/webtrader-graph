<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MarketHolidayRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Jour de fermeture d'une place de cotation : férié, ou fermeture exceptionnelle ajoutée à la main.
 */
#[ORM\Entity(repositoryClass: MarketHolidayRepository::class)]
#[ORM\Table(name: 'market_holiday')]
#[ORM\UniqueConstraint(name: 'uniq_market_holiday_exchange_date', columns: ['exchange', 'date'])]
#[UniqueEntity(fields: ['exchange', 'date'], message: 'Ce jour est déjà fermé sur cette place.')]
class MarketHoliday
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 20)]
    private ?string $exchange = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull]
    private ?\DateTimeImmutable $date = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private ?string $label = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExchange(): ?string
    {
        return $this->exchange;
    }

    public function setExchange(string $exchange): static
    {
        $this->exchange = $exchange;

        return $this;
    }

    public function getDate(): ?\DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(\DateTimeImmutable $date): static
    {
        $this->date = $date;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(string $label): static
    {
        $this->label = $label;

        return $this;
    }
}
