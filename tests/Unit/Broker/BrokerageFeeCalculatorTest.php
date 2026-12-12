<?php

declare(strict_types=1);

namespace App\Tests\Unit\Broker;

use App\Broker\BrokerageFeeCalculator;
use App\Entity\Line;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * La grille réelle du courtier est vérifiée dans tests/Integration/Broker.
 */
final class BrokerageFeeCalculatorTest extends TestCase
{
    #[TestWith([50.0, 0.5], 'pourcentage')]
    #[TestWith([100.0, 1.0], 'borne incluse')]
    #[TestWith([100.01, 2.0], 'tranche suivante dès le centime de plus')]
    #[TestWith([100.004, 1.0], 'montant arrondi au centime avant la comparaison')]
    #[TestWith([33.33, 0.33], 'frais arrondis au centime')]
    #[TestWith([5000.0, 2.0], 'dernière tranche sans borne')]
    public function testChoisitLaTrancheDuMontant(float $amount, float $expected): void
    {
        $calculator = new BrokerageFeeCalculator([['up_to' => 100, 'percent' => 1], ['fixed' => 2]]);

        self::assertSame($expected, $calculator->calculate($amount));
    }

    public function testUneGrilleGratuiteEstAcceptee(): void
    {
        self::assertSame(0.0, (new BrokerageFeeCalculator([['fixed' => 0]]))->calculate(750));
    }

    /**
     * Les ordres ne sont pas additionnés : chacun paie ses propres frais. Un ordre sans limite ne compte pas.
     */
    public function testEstimeLesFraisDeChaqueOrdre(): void
    {
        $calculator = new BrokerageFeeCalculator([['up_to' => 100, 'fixed' => 1], ['fixed' => 5]]);
        $pending = [(new Line())->setInitialQuantity(4)->setVehicleBuyLimit('20.0000'), (new Line())->setInitialQuantity(3)->setVehicleBuyLimit('20.0000'), (new Line())->setInitialQuantity(3)];
        // Saisi à 120 €, puis recalculé à 60 € : le courtier prélèverait les frais du montant saisi
        $toCancel = [(new Line())->setInitialQuantity(6)->setVehicleBuyLimit('20.0000')->markPlaced(new \DateTimeImmutable('2027-03-04'))->setVehicleBuyLimit('10.0000')];

        self::assertSame(7.0, $calculator->estimate($pending, $toCancel));
        self::assertSame(0.0, $calculator->estimate([], []));
    }

    #[TestWith([0.0])]
    #[TestWith([-10.0])]
    public function testRefuseUnMontantNulOuNegatif(float $amount): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException("Le montant de l'ordre doit être supérieur à zéro."));

        (new BrokerageFeeCalculator([['fixed' => 1]]))->calculate($amount);
    }

    /**
     * @return iterable<string, array{list<array{up_to?: int|float, fixed?: int|float, percent?: int|float}>, string}>
     */
    public static function invalidGrids(): iterable
    {
        yield 'grille vide' => [[], 'La grille des frais est vide.'];
        yield 'ni fixe ni pourcentage' => [[['up_to' => 100], ['fixed' => 1]], 'Une tranche de frais a soit un montant fixe, soit un pourcentage.'];
        yield 'fixe et pourcentage' => [[['fixed' => 1, 'percent' => 1]], 'Une tranche de frais a soit un montant fixe, soit un pourcentage.'];
        yield 'frais négatifs' => [[['fixed' => -1]], 'Les frais ne peuvent pas être négatifs.'];
        yield 'dernière tranche bornée' => [[['up_to' => 100, 'fixed' => 1]], 'Toutes les tranches de frais ont une borne, sauf la dernière.'];
        yield 'borne manquante' => [[['fixed' => 1], ['fixed' => 2]], 'Toutes les tranches de frais ont une borne, sauf la dernière.'];
        yield 'bornes décroissantes' => [[['up_to' => 200, 'fixed' => 1], ['up_to' => 100, 'fixed' => 2], ['fixed' => 3]], 'Les bornes des tranches de frais doivent être croissantes.'];
    }

    /**
     * @param list<array{up_to?: int|float, fixed?: int|float, percent?: int|float}> $grid
     */
    #[DataProvider('invalidGrids')]
    public function testRefuseUneGrilleIncoherente(array $grid, string $message): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException($message));

        new BrokerageFeeCalculator($grid);
    }
}
