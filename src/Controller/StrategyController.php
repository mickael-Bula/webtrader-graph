<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class StrategyController extends AbstractController
{
    #[Route('/strategie', name: 'app_strategy', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('strategy/index.html.twig');
    }
}
