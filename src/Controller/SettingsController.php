<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Form\SettingsType;
use App\Repository\InstrumentRepository;
use App\Repository\QuoteRepository;
use App\Service\PortfolioSettings;
use App\Service\PortfolioSetup;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SettingsController extends AbstractController
{
    private const DEFAULT_VEHICLE = 'LVC.PA';

    public function __construct(
        private readonly InstrumentRepository $instrumentRepository,
        private readonly QuoteRepository $quoteRepository,
        private readonly PortfolioSetup $portfolioSetup,
    ) {
    }

    #[Route('/configuration', name: 'app_settings', methods: ['GET', 'POST'])]
    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $plan = $this->findPlan($user);
        $vehicle = $plan?->getVehicle() ?? $this->instrumentRepository->findOneBy(['symbol' => self::DEFAULT_VEHICLE]);
        $marketDay = null === $vehicle ? null : $this->quoteRepository->findLastMarketDay($vehicle);

        // Le portefeuille ne peut pas être configuré sans les cours
        if (null === $vehicle || null === $marketDay) {
            return $this->render('settings/unavailable.html.twig');
        }

        $isStarted = null !== $plan && $plan->hasStarted();
        $settings = null === $plan ? new PortfolioSettings() : PortfolioSettings::fromPlan($plan);

        $form = $this->createForm(SettingsType::class, $settings, ['size_only' => $isStarted]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $errors = null !== $plan && $isStarted
                ? $this->portfolioSetup->checkSize($plan, $settings)
                : $this->portfolioSetup->check($settings, $vehicle);
            foreach ($errors as $field => $message) {
                $form->get($field)->addError(new FormError($message));
            }

            if ([] === $errors) {
                if (null === $plan) {
                    $this->portfolioSetup->create($user, $vehicle, $settings);
                } elseif ($isStarted) {
                    $this->portfolioSetup->resize($plan, $settings);
                } else {
                    $this->portfolioSetup->update($plan, $settings);
                }
                $this->addFlash('success', $isStarted ? 'La taille des lignes est enregistrée.' : 'Votre configuration est enregistrée.');

                return $this->redirectToRoute('app_settings');
            }
        }

        return $this->render('settings/index.html.twig', [
            'form' => $form,
            'market_day' => $marketDay,
            'is_started' => $isStarted,
        ]);
    }

    private function findPlan(User $user): ?TradingPlan
    {
        $portfolio = $user->getPortfolios()->first();
        $plan = $portfolio instanceof Portfolio ? $portfolio->getTradingPlans()->first() : null;

        return $plan instanceof TradingPlan ? $plan : null;
    }
}
