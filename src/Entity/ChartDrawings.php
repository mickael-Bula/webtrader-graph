<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ChartDrawingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Tracés d'un utilisateur sur le graphique d'un actif (supports, résistances, lignes de tendance).
 *
 * La liste est enregistrée en entier, dans le format du graphique (assets/dashboard/drawings.js) : une nouvelle option de
 * tracé ne demande pas de migration.
 */
#[ORM\Entity(repositoryClass: ChartDrawingsRepository::class)]
#[ORM\Table(name: 'chart_drawings')]
#[ORM\UniqueConstraint(name: 'uniq_chart_drawings_owner_instrument', columns: ['owner_id', 'instrument_id'])]
#[UniqueEntity(fields: ['owner', 'instrument'], message: 'Les tracés de cet actif sont déjà enregistrés.')]
class ChartDrawings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?User $owner = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Instrument $instrument = null;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: Types::JSONB)]
    private array $drawings = [];

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Numéro de révision, augmenté à chaque enregistrement : il révèle un onglet resté sur d'anciens tracés */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    public function __construct()
    {
        $this->updatedAt = new \DateTimeImmutable();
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

    public function getInstrument(): ?Instrument
    {
        return $this->instrument;
    }

    public function setInstrument(Instrument $instrument): static
    {
        $this->instrument = $instrument;

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getDrawings(): array
    {
        return $this->drawings;
    }

    /**
     * Remplace toute la liste des tracés.
     *
     * @param list<array<string, mixed>> $drawings
     */
    public function setDrawings(array $drawings): static
    {
        $this->drawings = $drawings;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}
