<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CashMovement;
use App\Entity\User;
use App\Enum\CashMovementType;
use App\Form\CashMovementFormType;
use App\Repository\CashMovementRepository;
use App\Service\CashMovementInput;
use App\Service\CashMovementRecorder;
use App\Service\Dashboard\DashboardData;
use App\Service\PlanValuator;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Apports et retraits d'espèces du portefeuille : saisie, historique et suppression d'un mouvement saisi par erreur.
 */
final class CashMovementController extends AbstractController
{
    public function __construct(
        private readonly DashboardData $dashboardData,
        private readonly CashMovementRecorder $recorder,
        private readonly CashMovementRepository $cashMovementRepository,
        private readonly PlanValuator $planValuator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/especes', name: 'app_cash', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $portfolio = $this->dashboardData->findPlan($user)?->getPortfolio();
        if (null === $portfolio) {
            $this->addFlash('success', 'Configurez votre portefeuille avant d\'enregistrer un apport ou un retrait.');

            return $this->redirectToRoute('app_settings');
        }

        $input = new CashMovementInput();
        $input->valueDate = $this->today();
        $form = $this->createForm(CashMovementFormType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $movement = CashMovementType::DEPOSIT === $input->type
                    ? $this->recorder->deposit($portfolio, (float) $input->amount, $this->valueDate($input), $input->comment)
                    : $this->recorder->withdraw($portfolio, (float) $input->amount, $this->valueDate($input), $input->comment);
                $this->addFlash('cash_success', sprintf('%s enregistré.', CashMovementType::DEPOSIT === $movement->getType() ? 'Apport' : 'Retrait'));

                return $this->redirectToRoute('app_cash', [], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        $movements = $this->cashMovementRepository->findByPortfolio($portfolio);

        return $this->render('cash/index.html.twig', [
            'form' => $form,
            'portfolio' => $portfolio,
            'movements' => $movements,
            'netTotal' => array_sum(array_map(static fn (CashMovement $movement): float => (CashMovementType::DEPOSIT === $movement->getType() ? 1 : -1) * (float) $movement->getAmount(), $movements)),
            'cash' => $this->planValuator->cash($portfolio, $this->today()),
            'available' => $this->recorder->availableCash($portfolio),
        ]);
    }

    /**
     * Corrige le capital initial pour que les espèces égalent le solde lu chez le courtier.
     */
    #[Route('/especes/capital', name: 'app_cash_capital', methods: ['POST'])]
    public function alignCapital(Request $request, #[CurrentUser] User $user): Response
    {
        $portfolio = $this->dashboardData->findPlan($user)?->getPortfolio() ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('cash-capital', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        // Le navigateur envoie un point décimal ; une virgule saisie à la main est acceptée
        $input = str_replace([',', ' '], ['.', ''], trim($request->getPayload()->getString('brokerCash')));
        if (!is_numeric($input)) {
            $this->addFlash('cash_error', 'Saisissez le solde espèces lu chez le courtier, en euros.');

            return $this->redirectToRoute('app_cash', [], Response::HTTP_SEE_OTHER);
        }

        $oldCapital = (float) $portfolio->getInitialCapital();
        try {
            $newCapital = $this->recorder->alignCashWithBroker($portfolio, (float) $input);
            $this->addFlash('cash_success', sprintf(
                'Capital initial corrigé : %s € → %s €.',
                number_format($oldCapital, 2, ',', ' '),
                number_format($newCapital, 2, ',', ' '),
            ));
        } catch (\DomainException $exception) {
            $this->addFlash('cash_error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_cash', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/especes/{id}/supprimer', name: 'app_cash_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(CashMovement $movement, Request $request, #[CurrentUser] User $user): Response
    {
        // Un mouvement d'un autre utilisateur est traité comme inexistant
        if ($movement->getPortfolio()?->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('cash-delete-'.$movement->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        try {
            $this->recorder->delete($movement);
            $this->addFlash('cash_success', 'Mouvement supprimé.');
        } catch (\DomainException $exception) {
            $this->addFlash('cash_error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_cash', [], Response::HTTP_SEE_OTHER);
    }

    private function valueDate(CashMovementInput $input): \DateTimeImmutable
    {
        return $input->valueDate ?? throw new \LogicException('La saisie doit être validée.');
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0);
    }
}
