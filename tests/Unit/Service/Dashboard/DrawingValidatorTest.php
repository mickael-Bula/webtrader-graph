<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dashboard;

use App\Service\Dashboard\DrawingValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DrawingValidatorTest extends TestCase
{
    private const HORIZONTAL = ['id' => 'a', 'type' => 'horizontal', 'price' => 7500];
    private const START = ['time' => '2026-12-01', 'price' => 8000.5];
    private const END = ['time' => '2026-12-08', 'price' => 8100];
    private const TREND = ['id' => 'b', 'type' => 'trend', 'points' => [self::START, self::END]];

    public function testRendLesTracesValidesSansLesModifier(): void
    {
        $drawings = [
            self::HORIZONTAL,
            [...self::HORIZONTAL, 'id' => 'c', 'color' => '#FF5252', 'width' => 4],
            self::TREND,
            [...self::TREND, 'id' => 'd', 'extendLeft' => true, 'extendRight' => false, 'color' => '#ffffff', 'width' => 1],
        ];

        self::assertSame($drawings, (new DrawingValidator())->validate($drawings));
        self::assertSame([], (new DrawingValidator())->validate([]));
    }

    public function testAccepteLeNombreMaximalDeTraces(): void
    {
        self::assertCount(DrawingValidator::MAX_DRAWINGS, (new DrawingValidator())->validate($this->horizontals(DrawingValidator::MAX_DRAWINGS)));
    }

    public function testRefuseUnTraceDeTrop(): void
    {
        $this->expectExceptionObject(new \DomainException('Un actif ne peut pas avoir plus de 200 tracés.'));

        (new DrawingValidator())->validate($this->horizontals(DrawingValidator::MAX_DRAWINGS + 1));
    }

    public function testRefuseDeuxIdentifiantsEgaux(): void
    {
        $this->expectExceptionObject(new \DomainException('Deux tracés ont le même identifiant.'));

        (new DrawingValidator())->validate([self::HORIZONTAL, [...self::TREND, 'id' => 'a']]);
    }

    /**
     * Sans comparaison stricte, PHP tient « 1 » et « 01 », ou « 1e1 » et « 10 », pour égaux.
     */
    public function testDistingueDesIdentifiantsNumeriquesProches(): void
    {
        $drawings = [[...self::HORIZONTAL, 'id' => '1e1'], [...self::HORIZONTAL, 'id' => '10']];

        self::assertSame($drawings, (new DrawingValidator())->validate($drawings));
    }

    #[DataProvider('invalidLists')]
    public function testRefuseCeQuiNEstPasUneListe(mixed $drawings): void
    {
        $this->expectExceptionObject(new \DomainException('La liste des tracés est invalide.'));

        (new DrawingValidator())->validate($drawings);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidLists(): iterable
    {
        yield 'absente' => [null];
        yield 'texte' => ['[]'];
        yield 'objet' => [['a' => self::HORIZONTAL]];
    }

    #[DataProvider('invalidDrawings')]
    public function testRefuseUnTraceInvalide(mixed $drawing): void
    {
        $this->expectExceptionObject(new \DomainException('Le tracé n° 2 est invalide.'));

        (new DrawingValidator())->validate([[...self::HORIZONTAL, 'id' => 'valide'], $drawing]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidDrawings(): iterable
    {
        yield 'pas un tracé' => ['horizontal'];
        yield 'sans identifiant' => [['type' => 'horizontal', 'price' => 7500]];
        yield 'identifiant vide' => [[...self::HORIZONTAL, 'id' => '']];
        yield 'identifiant trop long' => [[...self::HORIZONTAL, 'id' => str_repeat('a', 65)]];
        yield 'type inconnu' => [[...self::HORIZONTAL, 'type' => 'circle']];
        yield 'champ inconnu' => [[...self::HORIZONTAL, 'label' => 'Support']];
        yield 'champ d\'un autre type' => [[...self::HORIZONTAL, 'extendLeft' => true]];
        yield 'prix nul' => [[...self::HORIZONTAL, 'price' => 0]];
        yield 'prix en texte' => [[...self::HORIZONTAL, 'price' => '7500']];
        yield 'prix infini' => [[...self::HORIZONTAL, 'price' => \INF]];
        yield 'couleur nommée' => [[...self::HORIZONTAL, 'color' => 'red']];
        yield 'couleur suivie d\'un retour à la ligne' => [[...self::HORIZONTAL, 'color' => "#FF5252\n"]];
        yield 'couleur null' => [[...self::HORIZONTAL, 'color' => null]];
        yield 'épaisseur hors plage' => [[...self::HORIZONTAL, 'width' => 5]];
        yield 'prolongement non booléen' => [[...self::TREND, 'extendRight' => 1]];
        yield 'sans points' => [['id' => 'b', 'type' => 'trend']];
        yield 'un seul point' => [[...self::TREND, 'points' => [self::START]]];
        yield 'points inversés' => [[...self::TREND, 'points' => [self::END, self::START]]];
        yield 'points le même jour' => [[...self::TREND, 'points' => [self::START, self::START]]];
        yield 'date inexistante' => [[...self::TREND, 'points' => [['time' => '2026-02-30', 'price' => 1], self::END]]];
        yield 'champ inconnu sur un point' => [[...self::TREND, 'points' => [[...self::START, 'x' => 1], self::END]]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function horizontals(int $count): array
    {
        return array_map(static fn (int $index): array => [...self::HORIZONTAL, 'id' => 'ligne-'.$index], range(1, $count));
    }
}
