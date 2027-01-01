<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Bougie de 15 minutes, destinée à l'affichage : elle n'est jamais enregistrée en base ni lue par le moteur.
 */
final readonly class IntradayCandle
{
    /** Durée d'une bougie, en secondes */
    public const DURATION = 900;

    /**
     * @param \DateTimeImmutable $startsAt Début de la bougie, dans le fuseau de la place de cotation
     * @param int|null           $volume   Toujours nul pour un indice
     */
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public ?int $volume = null,
    ) {
    }

    /**
     * Indique si le cours a bougé ou donné lieu à des échanges. Après une clôture anticipée (24 et 31 décembre), Yahoo
     * répète le dernier cours de l'indice, sans volume, jusqu'à 17 h 30. Une bougie plate avec un volume est un
     * échange réel, fréquent sur le LVC.
     */
    public function isTraded(): bool
    {
        $isFlat = $this->open === $this->high && $this->high === $this->low && $this->low === $this->close;

        return !$isFlat || $this->volume > 0;
    }

    /**
     * Complète la bougie avec un point plus récent de la même période. Le volume reste celui de la bougie.
     */
    public function mergedWith(self $later): self
    {
        return new self(
            $this->startsAt,
            $this->open,
            max($this->high, $later->high),
            min($this->low, $later->low),
            $later->close,
            $this->volume,
        );
    }
}
