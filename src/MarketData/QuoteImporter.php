<?php

declare(strict_types=1);

namespace App\MarketData;

use App\Entity\Instrument;
use App\Entity\QuoteImport;
use App\Enum\ImportStatus;
use App\Repository\MarketHolidayRepository;
use App\Repository\QuoteGapRepository;
use App\Repository\QuoteRepository;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Télécharge les cotations d'un instrument, les enregistre et garde une trace de l'import.
 * Les séances manquantes sont ensuite cherchées d'après le calendrier de la place, et retentées aux imports suivants.
 */
final readonly class QuoteImporter
{
    /** Les derniers jours déjà enregistrés sont retéléchargés, au cas où leurs cours auraient été corrigés */
    private const OVERLAP = '-7 days';

    public function __construct(
        private MarketDataProviderInterface $provider,
        private QuoteRepository $quoteRepository,
        private QuoteGapRepository $quoteGapRepository,
        private MarketHolidayRepository $marketHolidayRepository,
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
        // Après un split, la période couvre tout l'historique
        $gapReason = $this->checkGaps($instrument, $import->getRequestedFrom() ?? $from, $to);
        if (null !== $gapReason) {
            $reasons[] = $gapReason;
        }

        if ([] === $reasons) {
            $import->setStatus(ImportStatus::SUCCESS);
        } else {
            $import
                ->setStatus(ImportStatus::PARTIAL)
                ->setError(implode(' ; ', $reasons));
        }
    }

    /**
     * Enregistre les séances manquantes de la période et marque comme comblées celles dont le cours est arrivé.
     * La séance du jour n'est contrôlée que le lendemain : avant 18 h 30, elle n'est pas encore disponible.
     *
     * @return string|null Motif à signaler, s'il reste des séances manquantes ou si le calendrier ne permet pas de les chercher
     */
    private function checkGaps(Instrument $instrument, \DateTimeImmutable $from, \DateTimeImmutable $to): ?string
    {
        $now = $this->clock->now();
        $this->quoteGapRepository->markFilled($instrument, $now);

        // Sans place de cotation, pas de calendrier : les séances manquantes ne sont pas cherchées
        $exchange = $instrument->getExchange();
        if (null === $exchange) {
            return null;
        }

        $firstQuoteDate = $instrument->getFirstQuoteDate();
        $start = null === $firstQuoteDate ? $from : max($from, $firstQuoteDate);
        $end = $to->modify('-1 day');
        if ($start > $end) {
            return null;
        }

        $missingYears = $this->marketHolidayRepository->findYearsWithoutHolidays($exchange, (int) $start->format('Y'), (int) $end->format('Y'));
        if ([] !== $missingYears) {
            return sprintf(
                'Séances manquantes non cherchées : fériés de %s absents pour %s (lancer app:calendar:init)',
                $exchange,
                implode(', ', $missingYears),
            );
        }

        $this->quoteGapRepository->insertMissing($instrument, $exchange, $start, $end, $now);
        $openDates = $this->quoteGapRepository->findOpenDates($instrument, $start, $end);
        if ([] === $openDates) {
            return null;
        }

        return 'Séances manquantes : '.implode(', ', array_map(
            static fn (\DateTimeImmutable $date): string => $date->format('d/m/Y'),
            $openDates,
        ));
    }

    /**
     * Reprend à la dernière séance connue, moins quelques jours, ou plus tôt si une séance antérieure manque encore.
     */
    private function resumeDate(Instrument $instrument): \DateTimeImmutable
    {
        $lastTradingDate = $this->quoteRepository->findLastTradingDate($instrument);
        if (null === $lastTradingDate) {
            return $instrument->getFirstQuoteDate()
                ?? throw new \InvalidArgumentException(sprintf("La date du premier cours de %s n'est pas renseignée.", $instrument->getSymbol()));
        }

        $resumeDate = $lastTradingDate->modify(self::OVERLAP);
        $oldestGap = $this->quoteGapRepository->findOldestOpenDate($instrument);

        return null !== $oldestGap && $oldestGap < $resumeDate ? $oldestGap : $resumeDate;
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
