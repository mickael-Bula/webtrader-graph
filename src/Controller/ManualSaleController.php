<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Instrument;
use App\Entity\Line;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\LineStatus;
use App\Form\ManualSaleType;
use App\Repository\LineRepository;
use App\Repository\QuoteRepository;
use App\Service\Dashboard\DashboardData;
use App\Service\ManualSaleInput;
use App\Service\ManualTrade;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Saisie d'une vente passée chez le courtier en dehors de la stratégie : une ligne de trading, ou des parts CORE.
 */
final class ManualSaleController extends AbstractController
{
    public function __construct(
        private readonly DashboardData $dashboardData,
        private readonly ManualTrade $manualTrade,
        private readonly LineRepository $lineRepository,
        private readonly QuoteRepository $quoteRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/positions/{id}/vendre', name: 'app_position_sell', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function sellLine(Line $line, Request $request, #[CurrentUser] User $user): Response
    {
        $plan = $line->getCycle()?->getTradingPlan();
        $vehicle = $plan?->getVehicle();
        // Une ligne d'un autre utilisateur est traitée comme inexistante
        if (null === $plan || null === $vehicle || $plan->getPortfolio()?->getOwner() !== $user) {
            throw $this->createNotFoundException();
        }
        if ($line->isCore() || LineStatus::RUNNING !== $line->getStatus() || $line->getQuantity() <= 0) {
            $this->addFlash('position_error', "Cette ligne n'est plus détenue.");

            return $this->backToPositions();
        }

        return $this->handle($request, $plan, $vehicle, $line->getQuantity(), sprintf('Vendre R%d', $line->getRank()), $line);
    }

    #[Route('/positions/core/vendre', name: 'app_core_sell', methods: ['GET', 'POST'])]
    public function sellCore(Request $request, #[CurrentUser] User $user): Response
    {
        $plan = $this->dashboardData->findPlan($user);
        $vehicle = $plan?->getVehicle();
        if (null === $plan || null === $vehicle) {
            throw $this->createNotFoundException();
        }
        $coreQuantity = array_sum(array_map(static fn (Line $line): int => $line->getQuantity(), $this->lineRepository->findCoreOldestFirst($plan)));
        if (0 === $coreQuantity) {
            $this->addFlash('position_error', 'Le CORE ne détient aucune part.');

            return $this->backToPositions();
        }

        return $this->handle($request, $plan, $vehicle, $coreQuantity, 'Vendre du CORE', null);
    }

    /**
     * @param Line|null $line Ligne de trading vendue ; null pour une vente de parts CORE
     */
    private function handle(Request $request, TradingPlan $plan, Instrument $vehicle, int $heldQuantity, string $title, ?Line $line): Response
    {
        // Valeurs proposées : tout ce qui est détenu, aujourd'hui, au dernier cours
        $input = new ManualSaleInput();
        $input->tradeDate = $this->clock->now()->setTime(0, 0);
        $input->quantity = $heldQuantity;
        $input->vehiclePrice = $this->quoteRepository->findLastClose($vehicle, $this->clock->now());

        $form = $this->createForm(ManualSaleType::class, $input, [
            'held_quantity' => $heldQuantity,
            'quantity_help' => null === $line
                ? sprintf('%d parts CORE détenues, vendues des plus anciennes aux plus récentes.', $heldQuantity)
                : sprintf('%d parts détenues ; le reste garde sa cible.', $heldQuantity),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $underlyingPrice = $input->underlyingPrice ?? $this->underlyingClose($vehicle, $input);
            if (null === $underlyingPrice) {
                $form->get('underlyingPrice')->addError(new FormError('Aucune cotation du CAC à cette date : saisissez son cours.'));
            } elseif ($this->save($plan, $vehicle, $input, $underlyingPrice, $line, $form)) {
                return $this->backToPositions();
            }
        }

        return $this->render('position/sell.html.twig', [
            'form' => $form,
            'title' => $title,
            'line' => $line,
            'heldQuantity' => $heldQuantity,
        ]);
    }

    /**
     * @param FormInterface<ManualSaleInput> $form
     */
    private function save(TradingPlan $plan, Instrument $vehicle, ManualSaleInput $input, float $underlyingPrice, ?Line $line, FormInterface $form): bool
    {
        try {
            $sale = $input->toSale($underlyingPrice);
            $fees = null === $line ? $this->manualTrade->sellCore($plan, $sale) : $this->manualTrade->sellLine($line, $sale);
        } catch (\DomainException $exception) {
            $form->addError(new FormError($exception->getMessage()));

            return false;
        }

        $this->addFlash('position_success', sprintf(
            'Vente enregistrée : %d %s%s à %s € le %s%s.',
            $sale->quantity,
            $vehicle->getSymbol(),
            null === $line ? ' du CORE' : '',
            number_format($sale->vehiclePrice, 2, ',', ' '),
            $sale->tradeDate->format('d/m/Y'),
            $fees > 0 ? sprintf(', frais %s €', number_format($fees, 2, ',', ' ')) : '',
        ));

        return true;
    }

    private function underlyingClose(Instrument $vehicle, ManualSaleInput $input): ?float
    {
        $underlying = $vehicle->getUnderlying();
        if (null === $underlying || null === $input->tradeDate) {
            return null;
        }

        return $this->quoteRepository->findLastClose($underlying, $input->tradeDate);
    }

    private function backToPositions(): Response
    {
        return $this->redirectToRoute('app_home', ['onglet' => 'positions'], Response::HTTP_SEE_OTHER);
    }
}
