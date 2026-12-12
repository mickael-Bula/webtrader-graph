<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Line;
use App\Entity\User;
use App\Service\PositionRemover;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Suppression d'une position saisie à la main par erreur.
 */
final class PositionRemovalController extends AbstractController
{
    public function __construct(
        private readonly PositionRemover $positionRemover,
    ) {
    }

    #[Route('/positions/{id}/supprimer', name: 'app_position_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Line $line, Request $request, #[CurrentUser] User $user): Response
    {
        // Une ligne d'un autre utilisateur est traitée comme inexistante
        if ($line->getCycle()?->getTradingPlan()?->getPortfolio()?->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('position-delete-'.$line->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        try {
            $this->positionRemover->remove($line);
            $this->addFlash('position_success', 'Position supprimée.');
        } catch (\DomainException $exception) {
            $this->addFlash('position_error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_home', ['onglet' => 'positions'], Response::HTTP_SEE_OTHER);
    }
}
