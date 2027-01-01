<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\InstrumentType;
use App\MarketData\CachedIntradayCandles;
use App\MarketData\IntradayCandle;
use App\MarketData\MarketDataException;
use App\Repository\InstrumentRepository;
use App\Repository\QuoteRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fournit les cotations aux graphiques.
 */
final class QuoteController extends AbstractController
{
    #[Route('/api/quotes/{symbol}', name: 'app_quotes', methods: ['GET'])]
    public function show(string $symbol, InstrumentRepository $instrumentRepository, QuoteRepository $quoteRepository): JsonResponse
    {
        $instrument = $instrumentRepository->findOneBy(['symbol' => $symbol, 'isActive' => true]);
        if (null === $instrument) {
            throw $this->createNotFoundException(sprintf('Aucun instrument actif avec le symbole « %s ».', $symbol));
        }

        return $this->json([
            'symbol' => $instrument->getSymbol(),
            'name' => $instrument->getName(),
            'candles' => $quoteRepository->findCandles($instrument),
        ]);
    }

    /**
     * Bougies de 15 minutes des 60 dernières séances, réservées aux indices. Elles viennent de Yahoo, et non de la base.
     */
    #[Route('/api/quotes/{symbol}/intraday', name: 'app_quotes_intraday', methods: ['GET'])]
    public function intraday(string $symbol, InstrumentRepository $instrumentRepository, CachedIntradayCandles $cachedIntradayCandles): JsonResponse
    {
        $instrument = $instrumentRepository->findOneBy(['symbol' => $symbol, 'isActive' => true, 'type' => InstrumentType::INDEX]);
        if (null === $instrument) {
            throw $this->createNotFoundException(sprintf('Aucun indice actif avec le symbole « %s ».', $symbol));
        }

        try {
            $candles = $cachedIntradayCandles->get($symbol);
        } catch (MarketDataException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json([
            'symbol' => $instrument->getSymbol(),
            'name' => $instrument->getName(),
            'candles' => array_map(self::toChartCandle(...), $candles),
        ]);
    }

    /**
     * Le graphique affiche les heures en UTC : l'horodatage est décalé pour qu'il montre l'heure de la place de cotation.
     *
     * @return array{time: int, open: float, high: float, low: float, close: float, volume: int}
     */
    private static function toChartCandle(IntradayCandle $candle): array
    {
        return [
            'time' => $candle->startsAt->getTimestamp() + $candle->startsAt->getOffset(),
            'open' => $candle->open,
            'high' => $candle->high,
            'low' => $candle->low,
            'close' => $candle->close,
            'volume' => $candle->volume ?? 0,
        ];
    }
}
