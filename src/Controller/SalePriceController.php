<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Execution;
use App\Entity\User;
use App\Enum\ExecutionSide;
use App\Form\SalePriceType;
use App\Service\SaleCorrector;
use App\Service\SalePriceInput;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Correction du prix d'une vente et de ses frais, depuis la page Performance.
 */
final class SalePriceController extends AbstractController
{
    public function __construct(
        private readonly SaleCorrector $saleCorrector,
    ) {
    }

    #[Route('/ventes/{id}/prix', name: 'app_sale_price', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function correct(Execution $sale, Request $request, #[CurrentUser] User $user): Response
    {
        // Un achat, ou la vente d'un autre utilisateur, est traité comme inexistant
        if (ExecutionSide::SELL !== $sale->getSide() || $sale->getLine()?->getCycle()?->getTradingPlan()?->getPortfolio()?->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }

        $order = $this->saleCorrector->findOrder($sale);
        $input = new SalePriceInput();
        $input->price = (float) $sale->getPrice();
        $input->fees = $this->saleCorrector->orderFees($order);
        $form = $this->createForm(SalePriceType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $correction = $this->saleCorrector->correct($sale, $input->toPrice(), $input->fees);
                $this->addFlash('performance_success', sprintf('%s : %s.', $correction->title(), $correction->change()));

                return $this->redirectToRoute('app_performance', [], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('performance/price.html.twig', [
            'form' => $form,
            'sale' => $sale,
            'quantity' => $this->saleCorrector->orderQuantity($order),
            'lineCount' => count($order),
        ]);
    }
}
