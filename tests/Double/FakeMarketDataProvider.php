<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\MarketData\MarketDataException;
use App\MarketData\MarketDataProviderInterface;
use App\MarketData\QuoteHistory;

/**
 * Fournisseur de cotations simulé : renvoie les réponses prévues, dans l'ordre, et note les demandes reçues.
 */
final class FakeMarketDataProvider implements MarketDataProviderInterface
{
    /** @var list<string> Demandes reçues, sous la forme « symbole début fin » */
    public array $requests = [];

    /** @var list<QuoteHistory|MarketDataException> */
    private array $responses;

    public function __construct(QuoteHistory|MarketDataException ...$responses)
    {
        $this->responses = array_values($responses);
    }

    public function fetchDailyQuotes(string $symbol, \DateTimeImmutable $from, \DateTimeImmutable $to): QuoteHistory
    {
        $this->requests[] = sprintf('%s %s %s', $symbol, $from->format('Y-m-d'), $to->format('Y-m-d'));

        $response = array_shift($this->responses) ?? throw new \LogicException('Aucune réponse prévue pour cette demande.');

        return $response instanceof MarketDataException ? throw $response : $response;
    }
}
