<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Cycle;
use App\Entity\Line;
use App\Entity\LogEntry;
use App\Entity\Portfolio;
use App\Entity\TradingPlan;
use App\Enum\LogAction;
use App\Enum\LogContext;
use App\Enum\LogOrigin;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ajoute une entrée au journal, rattachée à l'objet concerné et à ses parents (ligne, cycle, plan, portefeuille).
 *
 * L'entrée est enregistrée par le flush() de l'appelant, dans la même transaction que l'action : l'une n'existe pas
 * sans l'autre.
 */
final readonly class TradeLogger
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Pour une ligne supprimée, passer son cycle : la base effacerait de toute façon le lien vers la ligne.
     *
     * @param array<string, mixed> $payload Données chiffrées de l'action (prix, quantités…)
     *
     * @throws \LogicException si l'objet n'est pas suivi par Doctrine (pas encore persisté, ou supprimé)
     */
    public function log(
        LogAction $action,
        string $message,
        Line|Cycle|TradingPlan|Portfolio $subject,
        ?LogContext $context = null,
        ?\DateTimeImmutable $marketDate = null,
        array $payload = [],
        LogOrigin $origin = LogOrigin::WORKFLOW,
    ): LogEntry {
        if (!$this->entityManager->contains($subject)) {
            throw new \LogicException("L'objet journalisé doit être persisté, et non supprimé.");
        }

        $line = $subject instanceof Line ? $subject : null;
        $cycle = $subject instanceof Cycle ? $subject : $line?->getCycle();
        $plan = $subject instanceof TradingPlan ? $subject : $cycle?->getTradingPlan();
        $portfolio = $subject instanceof Portfolio ? $subject : $plan?->getPortfolio();

        $entry = (new LogEntry())
            ->setPortfolio($portfolio)
            ->setTradingPlan($plan)
            ->setCycle($cycle)
            ->setLine($line)
            ->setAction($action)
            ->setContext($context)
            ->setOrigin($origin)
            ->setMessage($message)
            ->setPayload([] === $payload ? null : $payload)
            ->setMarketDate($marketDate);

        $this->entityManager->persist($entry);

        return $entry;
    }
}
