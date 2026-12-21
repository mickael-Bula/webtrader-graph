<?php

declare(strict_types=1);

namespace App\Service;

use App\Engine\CycleOpener;
use App\Entity\Instrument;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Entity\User;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use App\Enum\PositionSizing;
use App\MarketData\MarketDay;
use App\Repository\QuoteRepository;
use App\Strategy\GridCalculator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Crée le portefeuille d'un utilisateur, le plan qui applique la stratégie à un véhicule et son premier cycle d'achat.
 */
final readonly class PortfolioSetup
{
    private const PORTFOLIO_NAME = 'Portefeuille principal';

    public function __construct(
        private QuoteRepository $quoteRepository,
        private GridCalculator $gridCalculator,
        private CycleOpener $cycleOpener,
        private TradeLogger $tradeLogger,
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
     * Les premiers achats pourront avoir lieu à la séance qui suit la dernière cotation connue.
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
        $marketDay = $this->apply($settings, $portfolio, $plan, $vehicle);

        $this->entityManager->wrapInTransaction(function () use ($owner, $portfolio, $plan, $settings, $marketDay): void {
            $owner->addPortfolio($portfolio);
            $this->entityManager->persist($portfolio);
            $this->start($plan, $settings, $marketDay);
        });

        return $portfolio;
    }

    /**
     * Remplace les réglages d'un plan qui n'a encore rien acheté, ainsi que ses ordres en attente.
     *
     * @throws \DomainException          si un achat a déjà eu lieu, ou si le véhicule n'a pas encore de cotation
     * @throws \InvalidArgumentException si un réglage est refusé
     */
    public function update(TradingPlan $plan, PortfolioSettings $settings): void
    {
        if ($plan->hasStarted()) {
            throw new \DomainException('Un achat a déjà eu lieu : les réglages ne sont plus modifiables.');
        }

        $portfolio = $plan->getPortfolio();
        $vehicle = $plan->getVehicle();
        if (null === $portfolio || null === $vehicle) {
            throw new \LogicException('Le plan doit avoir un portefeuille et un véhicule.');
        }

        $marketDay = $this->apply($settings, $portfolio, $plan, $vehicle);

        $this->entityManager->wrapInTransaction(function () use ($plan, $settings, $marketDay): void {
            $this->removeCycles($plan, $marketDay);
            $this->start($plan, $settings, $marketDay);
        });
    }

    private function start(TradingPlan $plan, PortfolioSettings $settings, MarketDay $marketDay): void
    {
        $this->tradeLogger->log(LogAction::SETUP, 'Configuration enregistrée', $plan, LogContext::PARAM, $marketDay->date, [
            'capital' => $settings->capital,
            'positionSizing' => $settings->positionSizing?->value,
            'positionSize' => PositionSizing::FIXED === $settings->positionSizing ? $settings->positionSize : null,
            'positionSizePercent' => PositionSizing::PERCENT === $settings->positionSizing ? $settings->positionSizePercent : null,
            'spread' => $settings->spread,
            'referenceHigh' => $this->referenceHigh($settings, $marketDay),
        ], LogOrigin::USER);

        // L'ouverture du cycle relit le plan en base
        $this->entityManager->flush();
        $this->cycleOpener->open($plan, $this->referenceHigh($settings, $marketDay), $marketDay);
        $this->entityManager->flush();
    }

    private function removeCycles(TradingPlan $plan, MarketDay $marketDay): void
    {
        foreach ($plan->getCycles()->toArray() as $cycle) {
            // Les ordres saisis chez le courtier disparaissent avec leur cycle : le journal dit lesquels y annuler
            $placedOrders = [];
            foreach ($cycle->getLines() as $line) {
                if ($line->isPlacedOn($marketDay->date)) {
                    $placedOrders[] = sprintf('R%d : %d à %s €', $line->getRank(), $line->getPlacedQuantity(), number_format((float) $line->getPlacedVehicleLimit(), 2, ',', ' '));
                }
                $this->entityManager->remove($line);
            }
            $plan->removeCycle($cycle);
            $this->entityManager->remove($cycle);

            $message = 'Ordres en attente supprimés par la nouvelle configuration';
            if ([] !== $placedOrders) {
                $message .= sprintf(' ; à annuler chez le courtier : %s', implode(', ', $placedOrders));
            }
            $this->tradeLogger->log(LogAction::POSITION_CLEANUP, $message, $plan, LogContext::WAITING, $marketDay->date, origin: LogOrigin::USER);
        }
    }

    /**
     * @return MarketDay Dernière séance, à partir de laquelle la stratégie commence
     */
    private function apply(PortfolioSettings $settings, Portfolio $portfolio, TradingPlan $plan, Instrument $vehicle): MarketDay
    {
        $sizing = $settings->positionSizing;
        $amount = $this->lineAmount($settings);
        if (null === $settings->capital || null === $settings->accountType || null === $sizing || null === $amount) {
            throw new \InvalidArgumentException('Les réglages sont incomplets.');
        }

        $marketDay = $this->lastMarketDay($vehicle);
        $errors = $this->checkAgainst($settings, $marketDay);
        if ([] !== $errors) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $portfolio
            ->setInitialCapital(number_format($settings->capital, 2, '.', ''))
            ->setAccountType($settings->accountType);

        $plan
            ->setSpread($settings->spread)
            ->setPositionSizing($sizing)
            ->setLastProcessedDate($marketDay->date);
        // Seule la taille du mode choisi est reprise : l'autre garde la valeur du plan, pour pouvoir y revenir
        if (PositionSizing::PERCENT === $sizing) {
            $percent = $settings->positionSizePercent ?? throw new \LogicException('Le pourcentage a été contrôlé avec le montant.');
            $plan->setPositionSizePercent(number_format($percent, 2, '.', ''));
        } else {
            $plan->setPositionSize(number_format($amount, 2, '.', ''));
        }

        return $marketDay;
    }

    /**
     * @return array<string, string>
     */
    private function checkAgainst(PortfolioSettings $settings, MarketDay $marketDay): array
    {
        $errors = [];

        $vehicleClose = (float) $marketDay->vehicle->close;
        $amount = $this->lineAmount($settings);
        if (null !== $amount && $amount < $vehicleClose) {
            if (PositionSizing::PERCENT === $settings->positionSizing) {
                $errors['positionSizePercent'] = sprintf("Une ligne de %s %% du portefeuille, soit %s €, doit permettre d'acheter au moins une part (%s €).", $this->format((float) $settings->positionSizePercent), $this->format($amount), $this->format($vehicleClose));
            } else {
                $errors['positionSize'] = sprintf("Le montant d'une ligne doit permettre d'acheter au moins une part (%s €).", $this->format($vehicleClose));
            }
        }

        $underlyingClose = (float) $marketDay->underlying->close;
        $threshold = $this->firstThreshold($settings, $this->referenceHigh($settings, $marketDay));
        if ($threshold >= $underlyingClose) {
            $errors['referenceHigh'] = sprintf("Ce plus haut place le premier seuil d'achat à %s, au-dessus du dernier cours (%s).", $this->format($threshold), $this->format($underlyingClose));
        }

        return $errors;
    }

    /**
     * Montant d'une ligne au départ (€) : en mode pourcentage, rien n'est encore acheté, la base est donc le capital.
     *
     * @return float|null null si le mode ou sa taille manque
     */
    private function lineAmount(PortfolioSettings $settings): ?float
    {
        return match ($settings->positionSizing) {
            PositionSizing::FIXED => $settings->positionSize,
            PositionSizing::PERCENT => null === $settings->capital || null === $settings->positionSizePercent ? null : $settings->capital * $settings->positionSizePercent / 100,
            null => null,
        };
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
