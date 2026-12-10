<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Dashboard\DashboardData;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly DashboardData $dashboardData,
    ) {
    }

    #[Route('/', name: 'app_home')]
    public function index(#[CurrentUser] User $user): Response
    {
        return $this->render('home/index.html.twig', [
            'dashboard' => $this->dashboardData->build($user),
        ]);
    }
}
