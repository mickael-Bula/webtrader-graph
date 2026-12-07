<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Instrument;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\MarketData\MarketDay;
use App\Repository\QuoteRepository;
use App\Strategy\GridCalculator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Crée le portefeuille d'un utilisateur et le plan qui applique la stratégie à un véhicule.
 */
final readonly class PortfolioSetup
{
    private const PORTFOLIO_NAME = 'Portefeuille principal';

    public function __construct(
        private QuoteRepository $quoteRepository,
        private GridCalculator $gridCalculator,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Compare les réglages aux derniers cours. Suppose que les contraintes de PortfolioSettings sont respectées.
     *
     * @return array<string, string> Message d'erreur de chaque réglage refusé, indexé par le nom de sa propriété
     *
     * @throws \DomainException si le véhicule n'a pas encore de cotation
     */
    public function check(PortfolioSettings $settings, Instrument $vehicle): array
    {
        return $this->checkAgainst($settings, $this->lastMarketDay($vehicle));
    }

    /**
     * La stratégie commencera à la séance qui suit la dernière cotation connue.
     *
     * @throws \DomainException          si l'utilisateur a déjà un portefeuille, ou si le véhicule n'a pas encore de cotation
     * @throws \InvalidArgumentException si un réglage est refusé
     */
    public function create(User $owner, Instrument $vehicle, PortfolioSettings $settings): Portfolio
    {
        if (!$owner->getPortfolios()->isEmpty()) {
            throw new \DomainException("L'utilisateur a déjà un portefeuille.");
        }

        $plan = (new TradingPlan())->setVehicle($vehicle);
        $portfolio = (new Portfolio())
            ->setName(self::PORTFOLIO_NAME)
            ->addTradingPlan($plan);
        $this->apply($settings, $portfolio, $plan, $vehicle);

        $owner->addPortfolio($portfolio);
        $this->entityManager->persist($portfolio);
        $this->entityManager->flush();

        return $portfolio;
    }

    /**
     * Remplace les réglages d'un plan qui n'a pas encore commencé à appliquer la stratégie.
     *
     * @throws \DomainException          si le plan a déjà un cycle d'achat, ou si le véhicule n'a pas encore de cotation
     * @throws \InvalidArgumentException si un réglage est refusé
     */
    public function update(TradingPlan $plan, PortfolioSettings $settings): void
    {
        if (!$plan->getCycles()->isEmpty()) {
            throw new \DomainException('La stratégie a déjà commencé : les réglages ne sont plus modifiables.');
        }

        $portfolio = $plan->getPortfolio();
        $vehicle = $plan->getVehicle();
        if (null === $portfolio || null === $vehicle) {
            throw new \LogicException('Le plan doit avoir un portefeuille et un véhicule.');
        }

        $this->apply($settings, $portfolio, $plan, $vehicle);
        $this->entityManager->flush();
    }

    private function apply(PortfolioSettings $settings, Portfolio $portfolio, TradingPlan $plan, Instrument $vehicle): void
    {
        if (null === $settings->capital || null === $settings->positionSize || null === $settings->accountType) {
            throw new \InvalidArgumentException('Les réglages sont incomplets.');
        }

        $marketDay = $this->lastMarketDay($vehicle);
        $errors = $this->checkAgainst($settings, $marketDay);
        if ([] !== $errors) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $referenceHigh = $this->referenceHigh($settings, $marketDay);

        $portfolio
            ->setInitialCapital(number_format($settings->capital, 2, '.', ''))
            ->setAccountType($settings->accountType);

        $plan
            ->setSpread($settings->spread)
            ->setPositionSize(number_format($settings->positionSize, 2, '.', ''))
            ->setUpperRange(number_format($referenceHigh, 4, '.', ''))
            ->setBuyLimit(number_format($this->firstThreshold($settings, $referenceHigh), 4, '.', ''))
            ->setLastProcessedDate($marketDay->date);
    }

    /**
     * @return array<string, string>
     */
    private function checkAgainst(PortfolioSettings $settings, MarketDay $marketDay): array
    {
        $errors = [];

        $vehicleClose = (float) $marketDay->vehicle->close;
        if (null !== $settings->positionSize && $settings->positionSize < $vehicleClose) {
            $errors['positionSize'] = sprintf("Le montant d'une ligne doit permettre d'acheter au moins une part (%s €).", $this->format($vehicleClose));
        }

        $underlyingClose = (float) $marketDay->underlying->close;
        $threshold = $this->firstThreshold($settings, $this->referenceHigh($settings, $marketDay));
        if ($threshold >= $underlyingClose) {
            $errors['referenceHigh'] = sprintf("Ce plus haut place le premier seuil d'achat à %s, au-dessus du dernier cours (%s).", $this->format($threshold), $this->format($underlyingClose));
        }

        return $errors;
    }

    private function lastMarketDay(Instrument $vehicle): MarketDay
    {
        return $this->quoteRepository->findLastMarketDay($vehicle)
            ?? throw new \DomainException(sprintf("Aucune cotation de %s : lancer d'abord l'import.", $vehicle->getSymbol()));
    }

    private function referenceHigh(PortfolioSettings $settings, MarketDay $marketDay): float
    {
        return $settings->referenceHigh ?? (float) $marketDay->underlying->high;
    }

    private function firstThreshold(PortfolioSettings $settings, float $referenceHigh): float
    {
        return $this->gridCalculator->calculate($referenceHigh, $settings->spread, 1)[1];
    }

    private function format(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }
}
