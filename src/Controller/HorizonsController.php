<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Instrument;
use App\Enum\InstrumentType;
use App\Repository\InstrumentRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Un même indice sur plusieurs horizons de temps, côte à côte.
 */
final class HorizonsController extends AbstractController
{
    #[Route('/horizons', name: 'app_horizons', methods: ['GET'])]
    public function index(Request $request, InstrumentRepository $instrumentRepository): Response
    {
        // Le 15 minutes n'est fourni que pour les indices et les matières premières ; le premier créé, le CAC, est affiché en premier
        $instruments = $instrumentRepository->findBy(['isActive' => true, 'type' => [InstrumentType::INDEX, InstrumentType::COMMODITY]], ['id' => 'ASC']);
        $symbols = array_map(static fn (Instrument $instrument): ?string => $instrument->getSymbol(), $instruments);
        // Actif sélectionné sur le dashboard ; s'il n'est pas proposé ici (LVC, EUR/USD), le premier est affiché
        $requested = $request->query->getString('symbol');

        return $this->render('horizons/index.html.twig', [
            'instruments' => $instruments,
            'selected_symbol' => in_array($requested, $symbols, true) ? $requested : ($symbols[0] ?? null),
        ]);
    }
}
