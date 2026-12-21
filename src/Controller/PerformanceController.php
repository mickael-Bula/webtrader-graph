<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Dashboard\DashboardData;
use App\Service\Performance\PerformanceData;
use App\Simulation\CachedSimulations;
use App\Simulation\SimulationJson;
use App\Simulation\SimulationRunner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Performance des ventes, comparées à l'achat de leur ligne, gain latent des lots détenus, et simulations de la stratégie.
 */
final class PerformanceController extends AbstractController
{
    /** Regroupements proposés, le premier par défaut */
    private const GROUPINGS = ['categorie' => 'Catégorie', 'phase' => 'Phase', 'annee' => 'Année', 'mois' => 'Mois'];

    public function __construct(
        private readonly DashboardData $dashboardData,
        private readonly PerformanceData $performanceData,
        private readonly SimulationRunner $simulationRunner,
        private readonly CachedSimulations $cachedSimulations,
        private readonly SimulationJson $simulationJson,
    ) {
    }

    /**
     * Simulations de la stratégie depuis chaque année, pour le graphique de la page. Le premier appel après un import peut
     * prendre quelques secondes, si la commande planifiée n'est pas encore passée.
     */
    #[Route('/performance/simulation', name: 'app_performance_simulation', methods: ['GET'])]
    public function simulation(#[CurrentUser] User $user): JsonResponse
    {
        $plan = $this->dashboardData->findPlan($user);
        if (null === $plan) {
            return $this->json(['error' => 'Configurez votre portefeuille avant de lancer une simulation.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $parameters = $this->simulationRunner->parameters($plan);
            $simulations = $this->cachedSimulations->get($plan);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->simulationJson->format($parameters, $simulations));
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
