<?php

declare(strict_types=1);

namespace App\Service\Dashboard;

/**
 * Regroupe par symbole les niveaux à tracer, en écartant ceux qui n'ont pas de prix.
 *
 * @internal
 */
final class LevelCollector
{
    /** @var array<string, list<array{price: float, title: string, style: string}>> */
    private array $levels = [];

    public function add(string $symbol, string|float|null $price, string $title, string $style): void
    {
        if (null === $price) {
            return;
        }
        $this->levels[$symbol][] = ['price' => (float) $price, 'title' => $title, 'style' => $style];
    }

    /**
     * @return array<string, list<array{price: float, title: string, style: string}>>
     */
    public function all(): array
    {
        return $this->levels;
    }
}
