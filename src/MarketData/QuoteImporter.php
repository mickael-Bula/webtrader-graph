<?php

declare(strict_types=1);

namespace App\MarketData;

use App\Entity\Instrument;
use App\Entity\QuoteImport;
use App\Enum\ImportStatus;
use App\Repository\QuoteRepository;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Télécharge les cotations d'un instrument, les enregistre et garde une trace de l'import.
 */
final readonly class QuoteImporter
{
    /** Les derniers jours déjà enregistrés sont retéléchargés, au cas où leurs cours auraient été corrigés */
    private const OVERLAP = '-7 days';

    public function __construct(
        private MarketDataProviderInterface $provider,
        private QuoteRepository $quoteRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Un échec du téléchargement ou de l'enregistrement ne lève pas d'exception : il est indiqué dans la trace retournée.
     *
     * @param \DateTimeImmutable|null $from Première séance à importer ; par défaut, l'import reprend là où il s'était arrêté
     *
     * @throws \InvalidArgumentException si la date de début est inconnue ou dans le futur
     */
    public function import(Instrument $instrument, ?\DateTimeImmutable $from = null): QuoteImport
    {
        $from ??= $this->resumeDate($instrument);
        $to = $this->today($instrument);

        if ($from > $to) {
            throw new \InvalidArgumentException(sprintf("L'import de %s ne peut pas commencer dans le futur (%s).", $instrument->getSymbol(), $from->format('d/m/Y')));
        }

        $import = (new QuoteImport())
            ->setInstrument($instrument)
            ->setRequestedFrom($from)
            ->setRequestedTo($to);
        $this->entityManager->persist($import);
        $this->entityManager->flush();

        try {
            $this->downloadAndSave($import, $instrument, $from, $to);
        } catch (MarketDataException|DatabaseException $e) {
            $import->setStatus(ImportStatus::FAILED)->setError($e->getMessage());
        }

        $import->setFinishedAt($this->clock->now());
        $this->entityManager->flush();

        return $import;
    }

    private function downloadAndSave(QuoteImport $import, Instrument $instrument, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $symbol = (string) $instrument->getSymbol();
        $history = $this->provider->fetchDailyQuotes($symbol, $from, $to);

        // Après un split, les cours déjà enregistrés ne sont plus à la bonne échelle : tout l'historique est repris
        $firstQuoteDate = $instrument->getFirstQuoteDate();
        if ([] !== $history->splitDates && null !== $firstQuoteDate && $firstQuoteDate < $from) {
            $import->setRequestedFrom($firstQuoteDate);
            $history = $this->provider->fetchDailyQuotes($symbol, $firstQuoteDate, $to);
        }

        $accepted = [];
        $inconsistentDates = [];
        $untradedDates = [];
        foreach ($history->quotes as $quote) {
            if (!$quote->isConsistent()) {
                $inconsistentDates[] = $quote->tradingDate->format('d/m/Y');
            } elseif (!$quote->isTraded()) {
                $untradedDates[] = $quote->tradingDate->format('d/m/Y');
            } else {
                $accepted[] = $quote;
            }
        }

        $import->setRowsUpserted($this->quoteRepository->upsert($instrument, $accepted));

        $reasons = [];
        if ([] !== $inconsistentDates) {
            $reasons[] = 'Cours incohérents écartés : '.implode(', ', $inconsistentDates);
        }
        if ([] !== $untradedDates) {
            $reasons[] = 'Séances sans échange écartées : '.implode(', ', $untradedDates);
        }

        if ([] === $reasons) {
            $import->setStatus(ImportStatus::SUCCESS);
        } else {
            $import
                ->setStatus(ImportStatus::PARTIAL)
                ->setError(implode(' ; ', $reasons));
        }
    }

    private function resumeDate(Instrument $instrument): \DateTimeImmutable
    {
        return $this->quoteRepository->findLastTradingDate($instrument)?->modify(self::OVERLAP)
            ?? $instrument->getFirstQuoteDate()
            ?? throw new \InvalidArgumentException(sprintf("La date du premier cours de %s n'est pas renseignée.", $instrument->getSymbol()));
    }

    /**
     * Date du jour sur la place de cotation.
     */
    private function today(Instrument $instrument): \DateTimeImmutable
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone($instrument->getExchangeTimezone()));

        return new \DateTimeImmutable($now->format('Y-m-d'));
    }
}
