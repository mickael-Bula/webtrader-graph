<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\InstrumentRepository;
use App\Repository\QuoteRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fournit les cotations au graphique du dashboard.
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
}
