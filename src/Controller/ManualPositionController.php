<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Form\ManualPositionType;
use App\Repository\CycleRepository;
use App\Repository\QuoteRepository;
use App\Service\Dashboard\DashboardData;
use App\Service\ManualPositionInput;
use App\Service\ManualTrade;
use App\Service\PlanValuator;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Saisie d'une position déjà achetée chez le courtier.
 */
final class ManualPositionController extends AbstractController
{
    public function __construct(
        private readonly DashboardData $dashboardData,
        private readonly ManualTrade $manualTrade,
        private readonly QuoteRepository $quoteRepository,
        private readonly PlanValuator $planValuator,
        private readonly ClockInterface $clock,
        private readonly CycleRepository $cycleRepository,
    ) {
    }

    #[Route('/positions/ajouter', name: 'app_position_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] User $user): Response
    {
        $plan = $this->dashboardData->findPlan($user);
        $vehicle = $plan?->getVehicle();
        if (null === $plan || null === $vehicle) {
            $this->addFlash('success', 'Configurez votre portefeuille avant d\'ajouter une position.');

            return $this->redirectToRoute('app_settings');
        }

        $input = new ManualPositionInput();
        $form = $this->createForm(ManualPositionType::class, $input, [
            'sell_target_help' => $this->sellTargetHelp($plan, $vehicle),
            'cycles' => $this->cycleRepository->findRunningManual($plan),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $underlyingPrice = $input->underlyingPrice ?? $this->underlyingClose($vehicle, $input);
            if (null === $underlyingPrice) {
                $form->get('underlyingPrice')->addError(new FormError('Aucune cotation du CAC à cette date : saisissez son cours.'));
            } elseif ($this->save($plan, $input, $underlyingPrice, $form)) {
                return $this->redirectToRoute('app_home', ['onglet' => 'positions'], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('position/new.html.twig', [
            'form' => $form,
            'cash' => $this->cash($plan, $vehicle),
        ]);
    }

    /**
     * @param FormInterface<ManualPositionInput> $form
     */
    private function save(TradingPlan $plan, ManualPositionInput $input, float $underlyingPrice, FormInterface $form): bool
    {
        try {
            $line = $this->manualTrade->addPosition($plan, $input->toPosition($underlyingPrice));
        } catch (\DomainException $exception) {
            $form->addError(new FormError($exception->getMessage()));

            return false;
        }

        $fees = (float) $this->manualTrade->findPurchase($line)?->getFees();
        $this->addFlash('position_success', sprintf(
            'Position enregistrée : %d %s à %s € le %s%s%s.',
            $line->getQuantity(),
            $plan->getVehicle()?->getSymbol(),
            number_format((float) $input->vehiclePrice, 2, ',', ' '),
            $input->tradeDate?->format('d/m/Y'),
            $fees > 0 ? sprintf(', frais %s €', number_format($fees, 2, ',', ' ')) : '',
            $this->placement($line, $input),
        ));

        return true;
    }

    /**
     * Fin du message : CORE, ou place de la ligne si ce n'est pas le rang 1 d'un nouveau cycle.
     */
    private function placement(Line $line, ManualPositionInput $input): string
    {
        if ($line->isCore()) {
            return ', en CORE';
        }
        if (null !== $input->cycle) {
            return sprintf(', R%d du cycle du %s', $line->getRank(), $line->getCycle()?->getTriggeredOn()?->format('d/m/Y'));
        }

        return 1 === $line->getRank() ? '' : sprintf(', R%d', $line->getRank());
    }

    private function underlyingClose(Instrument $vehicle, ManualPositionInput $input): ?float
    {
        $underlying = $vehicle->getUnderlying();
        if (null === $underlying || null === $input->tradeDate) {
            return null;
        }

        return $this->quoteRepository->findLastClose($underlying, $input->tradeDate);
    }

    private function sellTargetHelp(TradingPlan $plan, Instrument $vehicle): string
    {
        $percent = (float) $plan->getSellTargetPercent();
        $leverage = (float) $vehicle->getLeverage();

        return sprintf(
            "Par défaut : prix d'achat + %s %% (%s %% × levier %s).",
            $this->number($percent * $leverage),
            $this->number($percent),
            $this->number($leverage),
        );
    }

    private function cash(TradingPlan $plan, Instrument $vehicle): ?float
    {
        $close = $this->quoteRepository->findLastClose($vehicle, $this->clock->now());

        return null === $close ? null : $this->planValuator->valuate($plan, $close, $this->clock->now()->setTime(0, 0))->cash;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
    }
}
