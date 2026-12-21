<?php

declare(strict_types=1);

namespace App\Service;

use App\Engine\CycleOpener;
use App\Engine\LimitRefresher;
use App\Engine\PositionSizer;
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
        private PositionSizer $positionSizer,
        private LimitRefresher $limitRefresher,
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

    /**
     * Compare une nouvelle taille de ligne au dernier cours, le portefeuille étant valorisé à sa clôture. Suppose que les
     * contraintes de PortfolioSettings sont respectées ; les autres réglages sont ignorés.
     *
     * @return array<string, string> Message d'erreur indexé par le nom de la propriété refusée
     *
     * @throws \DomainException          si le véhicule n'a pas encore de cotation
     * @throws \InvalidArgumentException si la taille est absente
     */
    public function checkSize(TradingPlan $plan, PortfolioSettings $settings): array
    {
        [$sizing, $size] = $this->requestedSize($settings);
        $marketDay = $this->lastMarketDay($this->vehicle($plan));

        return $this->sizeErrors($settings, $this->positionSizer->amountFor($plan, $marketDay, $sizing, $size), $marketDay);
    }

    /**
     * Change la taille des lignes, même après un achat. Les autres réglages ne changent pas. Les ordres en attente
     * gardent leur limite, et leur quantité est recalculée pour la séance suivante.
     *
     * @throws \DomainException          si le véhicule n'a pas encore de cotation
     * @throws \InvalidArgumentException si la taille est absente ou refusée
     */
    public function resize(TradingPlan $plan, PortfolioSettings $settings): void
    {
        $errors = $this->checkSize($plan, $settings);
        if ([] !== $errors) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        [$sizing, $size] = $this->requestedSize($settings);
        $formerSize = $this->describeSize($plan);
        $plan->setPositionSizing($sizing);
        if (PositionSizing::PERCENT === $sizing) {
            $plan->setPositionSizePercent(number_format($size, 2, '.', ''));
        } else {
            $plan->setPositionSize(number_format($size, 2, '.', ''));
        }
        $newSize = $this->describeSize($plan);
        if ($newSize === $formerSize) {
            return;
        }

        $marketDay = $this->lastMarketDay($this->vehicle($plan));
        $this->entityManager->wrapInTransaction(function () use ($plan, $marketDay, $formerSize, $newSize): void {
            $this->tradeLogger->log(LogAction::SETUP, sprintf('Taille des lignes modifiée : %s → %s', $formerSize, $newSize), $plan, LogContext::PARAM, $marketDay->date, [
                'positionSizing' => $plan->getPositionSizing()->value,
                'positionSize' => $plan->getPositionSize(),
                'positionSizePercent' => $plan->getPositionSizePercent(),
            ], LogOrigin::USER);

            // Le recalcul relit le plan et ses lignes en base
            $this->entityManager->flush();
            $this->limitRefresher->requantify($plan, $marketDay);
            $this->entityManager->flush();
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

        $amount = $this->lineAmount($settings);
        if (null !== $amount) {
            $errors = $this->sizeErrors($settings, $amount, $marketDay);
        }

        $underlyingClose = (float) $marketDay->underlying->close;
        $threshold = $this->firstThreshold($settings, $this->referenceHigh($settings, $marketDay));
        if ($threshold >= $underlyingClose) {
            $errors['referenceHigh'] = sprintf("Ce plus haut place le premier seuil d'achat à %s, au-dessus du dernier cours (%s).", $this->format($threshold), $this->format($underlyingClose));
        }

        return $errors;
    }

    /**
     * @param float $amount Montant d'une ligne (€) avec la taille demandée
     *
     * @return array<string, string>
     */
    private function sizeErrors(PortfolioSettings $settings, float $amount, MarketDay $marketDay): array
    {
        $vehicleClose = (float) $marketDay->vehicle->close;
        if ($amount >= $vehicleClose) {
            return [];
        }

        if (PositionSizing::PERCENT === $settings->positionSizing) {
            return ['positionSizePercent' => sprintf("Une ligne de %s %% du portefeuille, soit %s €, doit permettre d'acheter au moins une part (%s €).", $this->format((float) $settings->positionSizePercent), $this->format($amount), $this->format($vehicleClose))];
        }

        return ['positionSize' => sprintf("Le montant d'une ligne doit permettre d'acheter au moins une part (%s €).", $this->format($vehicleClose))];
    }

    /**
     * @return array{PositionSizing, float} Mode demandé et sa taille : montant (€) ou pourcentage
     *
     * @throws \InvalidArgumentException si le mode ou sa taille manque
     */
    private function requestedSize(PortfolioSettings $settings): array
    {
        $size = match ($settings->positionSizing) {
            PositionSizing::FIXED => $settings->positionSize,
            PositionSizing::PERCENT => $settings->positionSizePercent,
            null => null,
        };
        if (null === $settings->positionSizing || null === $size) {
            throw new \InvalidArgumentException('La taille des lignes est incomplète.');
        }

        return [$settings->positionSizing, $size];
    }

    /**
     * Taille des lignes d'un plan, pour le journal : « 750,00 € » ou « 5,00 % du portefeuille ».
     */
    private function describeSize(TradingPlan $plan): string
    {
        return PositionSizing::PERCENT === $plan->getPositionSizing()
            ? sprintf('%s %% du portefeuille', $this->format((float) $plan->getPositionSizePercent()))
            : sprintf('%s €', $this->format((float) $plan->getPositionSize()));
    }

    private function vehicle(TradingPlan $plan): Instrument
    {
        return $plan->getVehicle() ?? throw new \LogicException('Le plan doit avoir un véhicule.');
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
