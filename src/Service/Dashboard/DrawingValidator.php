<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

/**
 * Contrôle les tracés reçus du navigateur avant leur enregistrement : mêmes règles que isValidDrawing()
 * (assets/dashboard/drawings.js), à faire évoluer ensemble.
 *
 * Un champ inconnu est refusé plutôt qu'écarté : une option oubliée ici se voit au premier essai, au lieu de se perdre.
 */
final class DrawingValidator
{
    /** Au-delà, l'envoi est anormal */
    public const MAX_DRAWINGS = 200;

    private const MAX_ID_LENGTH = 64;
    private const COMMON_KEYS = ['id', 'type', 'color', 'width'];
    private const TYPE_KEYS = [
        'horizontal' => ['price'],
        'trend' => ['points', 'extendLeft', 'extendRight'],
    ];
    private const WIDTHS = [1, 2, 3, 4];

    /**
     * @return list<array<string, mixed>> Tracés, inchangés
     *
     * @throws \DomainException si la liste ou un tracé est invalide
     */
    public function validate(mixed $drawings): array
    {
        if (!\is_array($drawings) || !array_is_list($drawings)) {
            throw new \DomainException('La liste des tracés est invalide.');
        }

        if (\count($drawings) > self::MAX_DRAWINGS) {
            throw new \DomainException(sprintf('Un actif ne peut pas avoir plus de %d tracés.', self::MAX_DRAWINGS));
        }

        $valid = [];
        $ids = [];
        foreach ($drawings as $index => $drawing) {
            if (!\is_array($drawing) || !$this->isValid($drawing)) {
                throw new \DomainException(sprintf('Le tracé n° %d est invalide.', $index + 1));
            }

            $ids[] = $drawing['id'];
            $valid[] = $drawing;
        }

        if (\count(array_unique($ids, \SORT_STRING)) !== \count($ids)) {
            throw new \DomainException('Deux tracés ont le même identifiant.');
        }

        return $valid;
    }

    /**
     * @param array<mixed> $drawing
     */
    private function isValid(array $drawing): bool
    {
        $id = $drawing['id'] ?? null;
        $type = $drawing['type'] ?? null;
        if (!\is_string($id) || '' === $id || \strlen($id) > self::MAX_ID_LENGTH || !\is_string($type) || !isset(self::TYPE_KEYS[$type])) {
            return false;
        }

        if ([] !== array_diff(array_keys($drawing), self::COMMON_KEYS, self::TYPE_KEYS[$type])) {
            return false;
        }

        // Champs facultatifs : absents ou valides, jamais null
        if (\array_key_exists('color', $drawing) && (!\is_string($drawing['color']) || 1 !== preg_match('/^#[0-9A-F]{6}$/iD', $drawing['color']))) {
            return false;
        }
        if (\array_key_exists('width', $drawing) && !\in_array($drawing['width'], self::WIDTHS, true)) {
            return false;
        }

        return 'horizontal' === $type ? $this->isPrice($drawing['price'] ?? null) : $this->isTrend($drawing);
    }

    /**
     * @param array<mixed> $drawing
     */
    private function isTrend(array $drawing): bool
    {
        foreach (['extendLeft', 'extendRight'] as $key) {
            if (\array_key_exists($key, $drawing) && !\is_bool($drawing[$key])) {
                return false;
            }
        }

        $points = $drawing['points'] ?? null;
        if (!\is_array($points) || !array_is_list($points) || 2 !== \count($points)) {
            return false;
        }

        $times = [];
        foreach ($points as $point) {
            if (!\is_array($point) || 2 !== \count($point) || !$this->isPrice($point['price'] ?? null)) {
                return false;
            }

            $time = $point['time'] ?? null;
            if (!\is_string($time) || !$this->isDate($time)) {
                return false;
            }
            $times[] = $time;
        }

        // Au format AAAA-MM-JJ, l'ordre alphabétique est l'ordre chronologique
        return strcmp($times[0], $times[1]) < 0;
    }

    private function isPrice(mixed $value): bool
    {
        return (\is_int($value) || \is_float($value)) && is_finite((float) $value) && $value > 0;
    }

    /**
     * Date AAAA-MM-JJ qui existe au calendrier.
     */
    private function isDate(string $value): bool
    {
        return 1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
