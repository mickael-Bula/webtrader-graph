<?php

declare(strict_types=1);

namespace App\Controller;

use App\Broker\OrderPlacement;
use App\Entity\Line;
use App\Entity\User;
use App\Service\Dashboard\DashboardData;
use App\Service\ManualTrade;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Actions de l'utilisateur sur les ordres : saisis ou annulés chez le courtier, retirés de la stratégie.
 */
final class BrokerOrderController extends AbstractController
{
    public function __construct(
        private readonly OrderPlacement $orderPlacement,
        private readonly DashboardData $dashboardData,
        private readonly ManualTrade $manualTrade,
    ) {
    }

    #[Route('/ordres/{id}/saisi', name: 'app_order_placed', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function placed(Line $line, Request $request, #[CurrentUser] User $user): Response
    {
        $this->denyUnlessOwned($line, $user);
        $this->denyUnlessValidToken('order-placed-'.$line->getId(), $request);

        $expiresAt = $this->expiresAt($request);
        if (null !== $expiresAt) {
            try {
                $placed = $this->orderPlacement->markPlaced($line, $expiresAt);
                // Un deuxième envoi du même formulaire n'est pas une erreur
                $this->addFlash('broker_success', sprintf($placed ? "L'ordre R%d est enregistré comme saisi." : "L'ordre R%d est déjà enregistré comme saisi.", $line->getRank()));
            } catch (\DomainException $exception) {
                $this->addFlash('broker_error', $exception->getMessage());
            }
        }

        return $this->backToOrders();
    }

    #[Route('/ordres/saisis', name: 'app_orders_placed', methods: ['POST'])]
    public function allPlaced(Request $request, #[CurrentUser] User $user): Response
    {
        $plan = $this->dashboardData->findPlan($user) ?? throw $this->createNotFoundException();
        $this->denyUnlessValidToken('orders-placed', $request);

        $expiresAt = $this->expiresAt($request);
        if (null !== $expiresAt) {
            $count = $this->orderPlacement->markAllPlaced($plan, $expiresAt);
            $this->addFlash('broker_success', 0 === $count
                // Le bouton n'est proposé que s'il reste un ordre à saisir : c'est un deuxième envoi
                ? 'Les ordres sont déjà enregistrés comme saisis.'
                : sprintf('%d ordre%s enregistré%2$s comme saisi%2$s.', $count, $count > 1 ? 's' : ''));
        }

        return $this->backToOrders();
    }

    #[Route('/ordres/{id}/annule', name: 'app_order_cancelled', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancelled(Line $line, Request $request, #[CurrentUser] User $user): Response
    {
        $this->denyUnlessOwned($line, $user);
        $this->denyUnlessValidToken('order-cancelled-'.$line->getId(), $request);

        $this->attempt(fn () => $this->orderPlacement->confirmCancellation($line), sprintf("L'annulation de l'ordre R%d est enregistrée.", $line->getRank()));

        return $this->backToOrders();
    }

    #[Route('/ordres/{id}/retirer', name: 'app_order_withdraw', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function withdraw(Line $line, Request $request, #[CurrentUser] User $user): Response
    {
        $this->denyUnlessOwned($line, $user);
        $this->denyUnlessValidToken('order-withdraw-'.$line->getId(), $request);

        $rank = $line->getRank();
        try {
            $toCancel = $this->manualTrade->withdrawOrder($line);
            $this->addFlash('broker_success', $toCancel
                ? sprintf("L'ordre R%d est retiré : annulez-le chez le courtier, puis confirmez avec « Annulé ».", $rank)
                : sprintf("L'ordre R%d est retiré.", $rank));
        } catch (\DomainException $exception) {
            $this->addFlash('broker_error', $exception->getMessage());
        }

        return $this->backToOrders();
    }

    /**
     * Un ordre d'un autre utilisateur est traité comme inexistant.
     */
    private function denyUnlessOwned(Line $line, User $user): void
    {
        if ($line->getCycle()?->getTradingPlan()?->getPortfolio()?->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }
    }

    private function denyUnlessValidToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
    }

    private function expiresAt(Request $request): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->getPayload()->getString('expiresAt'));
        if (false === $date) {
            $this->addFlash('broker_error', 'La date de validité est invalide.');

            return null;
        }

        return $date;
    }

    /**
     * @param callable(): void $action
     */
    private function attempt(callable $action, string $success): void
    {
        try {
            $action();
            $this->addFlash('broker_success', $success);
        } catch (\DomainException $exception) {
            $this->addFlash('broker_error', $exception->getMessage());
        }
    }

    private function backToOrders(): RedirectResponse
    {
        return $this->redirectToRoute('app_home', ['onglet' => 'ordres'], Response::HTTP_SEE_OTHER);
    }
}
