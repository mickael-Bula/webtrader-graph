<?php

declare(strict_types=1);

namespace App\MarketData;

/**
 * Cotation d'une séance, indépendante de la base de données. Les cours sont arrondis à 4 décimales, comme en base.
 */
final readonly class QuoteData
{
    public string $open;
    public string $high;
    public string $low;
    public string $close;
    public ?string $adjClose;

    /**
     * @param \DateTimeImmutable $tradingDate Date de la séance, dans le fuseau de la place de cotation
     */
    public function __construct(
        public \DateTimeImmutable $tradingDate,
        float $open,
        float $high,
        float $low,
        float $close,
        ?float $adjClose = null,
        public ?int $volume = null,
    ) {
        $this->open = self::round($open);
        $this->high = self::round($high);
        $this->low = self::round($low);
        $this->close = self::round($close);
        $this->adjClose = null === $adjClose ? null : self::round($adjClose);
    }

    /**
     * Indique si les cours sont cohérents entre eux. Reprend la contrainte chk_quote_ohlc de la base.
     */
    public function isConsistent(): bool
    {
        $open = (float) $this->open;
        $high = (float) $this->high;
        $low = (float) $this->low;
        $close = (float) $this->close;

        return $low > 0 && $low <= min($open, $close) && $high >= max($open, $close);
    }

    /**
     * Indique si la séance a donné lieu à des échanges. Yahoo publie parfois, pour une séance sans échange ou dont il n'a
     * pas les cours, un cours fixe sans volume : une valeur indicative, et non un prix auquel on pouvait acheter ou vendre.
     * Un volume inconnu (null) ne permet pas de conclure, et le volume nul d'un indice le jour même ne suffit pas.
     */
    public function isTraded(): bool
    {
        $isFlat = $this->open === $this->high && $this->high === $this->low && $this->low === $this->close;

        return !($isFlat && 0 === $this->volume);
    }

    private static function round(float $price): string
    {
        return number_format($price, 4, '.', '');
    }
}
