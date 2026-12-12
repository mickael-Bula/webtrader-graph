<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Line;
use App\Entity\User;
use App\Enum\LineStatus;
use App\Form\PurchasePriceType;
use App\Service\ManualTrade;
use App\Service\PositionRemover;
use App\Service\PriceCorrection;
use App\Service\PurchasePriceInput;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Correction du prix d'achat d'une ligne détenue, CORE compris, et de ses frais.
 */
final class PurchasePriceController extends AbstractController
{
    public function __construct(
        private readonly ManualTrade $manualTrade,
        private readonly PositionRemover $positionRemover,
    ) {
    }

    #[Route('/positions/{id}/prix-achat', name: 'app_position_price', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function correct(Line $line, Request $request, #[CurrentUser] User $user): Response
    {
        // Une ligne d'un autre utilisateur est traitée comme inexistante
        if ($line->getCycle()?->getTradingPlan()?->getPortfolio()?->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }
        $purchase = $this->manualTrade->findPurchase($line);
        if (null === $purchase || LineStatus::RUNNING !== $line->getStatus() || $line->getQuantity() <= 0) {
            $this->addFlash('position_error', "Cette ligne n'est plus détenue.");

            return $this->backToPositions();
        }

        $input = new PurchasePriceInput();
        $input->price = (float) $purchase->getPrice();
        $input->fees = (float) $purchase->getFees();
        $form = $this->createForm(PurchasePriceType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->confirm($this->manualTrade->correctPurchasePrice($line, $input->toPrice(), $input->fees));

                return $this->backToPositions();
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('position/price.html.twig', [
            'form' => $form,
            'line' => $line,
            'purchase' => $purchase,
            'manual' => $this->positionRemover->isManual($line),
            'removable' => $this->positionRemover->canRemove($line),
        ]);
    }

    /**
     * Une cible modifiée demande une action chez le courtier : ce message reste affiché, contrairement au premier.
     */
    private function confirm(PriceCorrection $correction): void
    {
        $this->addFlash('position_success', sprintf('%s : %s.', $correction->title(), $correction->change()));
        if (!$correction->isTargetChanged()) {
            return;
        }

        $warning = sprintf("Cible de revente : %s. Modifiez l'ordre de vente chez le courtier.", $correction->targetChange());
        if ($correction->isTargetReached) {
            $warning .= ' Elle est déjà atteinte par le dernier cours : le moteur peut vendre la ligne dès la prochaine séance.';
        }
        $this->addFlash('position_warning', $warning);
    }

    private function backToPositions(): Response
    {
        return $this->redirectToRoute('app_home', ['onglet' => 'positions'], Response::HTTP_SEE_OTHER);
    }
}
