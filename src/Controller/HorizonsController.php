<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\InstrumentType;
use App\Repository\InstrumentRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Un même indice sur plusieurs horizons de temps, côte à côte.
 */
final class HorizonsController extends AbstractController
{
    #[Route('/horizons', name: 'app_horizons', methods: ['GET'])]
    public function index(InstrumentRepository $instrumentRepository): Response
    {
        return $this->render('horizons/index.html.twig', [
            // Le 15 minutes n'est fourni que pour les indices et les matières premières ; le premier créé, le CAC, est affiché en premier
            'instruments' => $instrumentRepository->findBy(['isActive' => true, 'type' => [InstrumentType::INDEX, InstrumentType::COMMODITY]], ['id' => 'ASC']),
        ]);
    }
}
