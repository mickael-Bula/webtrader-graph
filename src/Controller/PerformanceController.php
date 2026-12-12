<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Dashboard\DashboardData;
use App\Service\Performance\PerformanceData;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Performance des ventes, comparées à l'achat de leur ligne, et gain latent des lots détenus.
 */
final class PerformanceController extends AbstractController
{
    /** Regroupements proposés, le premier par défaut */
    private const GROUPINGS = ['categorie' => 'Catégorie', 'phase' => 'Phase', 'annee' => 'Année', 'mois' => 'Mois'];

    public function __construct(
        private readonly DashboardData $dashboardData,
        private readonly PerformanceData $performanceData,
    ) {
    }

    #[Route('/performance', name: 'app_performance', methods: ['GET'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $plan = $this->dashboardData->findPlan($user);
        $performance = null === $plan ? null : $this->performanceData->build($plan);
        if (null === $performance) {
            $this->addFlash('success', 'Configurez votre portefeuille avant de consulter sa performance.');

            return $this->redirectToRoute('app_settings');
        }

        $grouping = $request->query->getString('groupe');
        if (!isset(self::GROUPINGS[$grouping])) {
            $grouping = array_key_first(self::GROUPINGS);
        }

        return $this->render('performance/index.html.twig', [
            'performance' => $performance,
            'groupings' => self::GROUPINGS,
            'grouping' => $grouping,
            'groups' => match ($grouping) {
                'phase' => $performance->report->byPhase(),
                'annee' => $performance->report->byYear(),
                'mois' => $performance->report->byMonth(),
                default => $performance->report->byCategory(),
            },
        ]);
    }
}
