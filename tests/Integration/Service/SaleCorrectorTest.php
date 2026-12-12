<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Engine\SaleProcessor;
use App\Entity\Execution;
use App\Entity\Line;
use App\Enum\ExecutionSide;
use App\Enum\LogAction;
use App\Enum\LogOrigin;
use App\Enum\Phase;
use App\Repository\ExecutionRepository;
use App\Service\ManualPosition;
use App\Service\ManualSale;
use App\Service\ManualTrade;
use App\Service\PlanValuation;
use App\Service\PlanValuator;
use App\Service\SaleCorrector;
use App\Tests\Integration\Engine\EngineTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Portefeuille de 7 500 €, frais d'achat nuls. Le PRU de chaque test est donné par ses achats.
 */
final class SaleCorrectorTest extends EngineTestCase
{
    private SaleCorrector $corrector;
    private ManualTrade $manualTrade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corrector = self::getContainer()->get(SaleCorrector::class);
        $this->manualTrade = self::getContainer()->get(ManualTrade::class);
    }

    public function testCorrigeLePrixDeLaVenteLesEspecesEtLaPlusValue(): void
    {
        $sale = $this->tradingSale();

        $correction = $this->corrector->correct($sale, 21.75);

        self::assertSame(['21.7500', '1.90', '20.0000', '68.10'], [$sale->getPrice(), $sale->getFees(), $sale->getPruBefore(), $sale->getRealizedPnl()]);
        self::assertNull($correction->target);
        // 7 500 − 800 + 870 − 1,90 €
        self::assertEqualsWithDelta(7568.10, $this->valuate()->cash, 0.001);
        self::assertEqualsWithDelta(68.10, $this->valuate()->realizedPnl, 0.001);

        $entries = $this->logEntries();
        $entry = end($entries);
        self::assertNotFalse($entry);
        self::assertSame('Prix de vente corrigé : 40 LVC.PA du 10/12/2026, 21,50 € → 21,75 €', $entry->getMessage());
        self::assertSame([LogAction::SELL, LogOrigin::USER], [$entry->getAction(), $entry->getOrigin()]);
    }

    public function testCorrigeLesFraisSeuls(): void
    {
        $sale = $this->tradingSale();

        $correction = $this->corrector->correct($sale, 21.5, 2.5);

        self::assertSame('Frais de vente corrigés : 1,90 € → 2,50 €', $correction->title().' : '.$correction->change());
        self::assertSame(['21.5000', '2.50', '57.50'], [$sale->getPrice(), $sale->getFees(), $sale->getRealizedPnl()]);
    }

    /**
     * Le moteur a vendu 33 parts à 24 € et en a gardé 7 : un autre prix ne change pas ces quantités.
     */
    public function testUneVenteDePhase2GardeSaPhaseEtSesQuantites(): void
    {
        $this->plan->getPortfolio()?->setInitialCapital('2500.00');
        $this->entityManager->flush();
        $line = $this->buy(40, 20.0);
        self::getContainer()->get(SaleProcessor::class)->process($this->plan, $this->marketDay(vehicleClose: 23, vehicleHigh: 24));
        $sale = $this->saleOf($line);

        $this->corrector->correct($sale, 24.15);

        self::assertSame([Phase::TWO, 33, LogOrigin::WORKFLOW], [$sale->getPhase(), $sale->getQuantity(), $sale->getOrigin()]);
        self::assertSame(7, $this->valuate()->coreQuantity);
        self::assertEqualsWithDelta(2500 - 800 + 33 * 24.15 - 1.90, $this->valuate()->cash, 0.001);
    }

    public function testLesLignesCoreDUnMemeOrdreSontCorrigeesEnsemble(): void
    {
        $lines = $this->coreLines();
        $this->manualTrade->sellCore($this->plan, $this->sale(120, 21.5));

        // La vente choisie est la seconde de l'ordre : la première est corrigée aussi
        $this->corrector->correct($this->saleOf($lines[1]), 22.0, 5.0);

        $sales = array_map($this->saleOf(...), $lines);
        self::assertSame(['22.0000', '22.0000'], array_map(static fn (Execution $sale): ?string => $sale->getPrice(), $sales));
        // 5 € × 100 / 120, et le reste
        self::assertSame(['4.17', '0.83'], array_map(static fn (Execution $sale): string => $sale->getFees(), $sales));
        self::assertSame(['395.83', '79.17'], array_map(static fn (Execution $sale): ?string => $sale->getRealizedPnl(), $sales));
        self::assertCount(1, array_filter($this->logEntries(), static fn ($entry): bool => 'Prix de vente corrigé : 120 LVC.PA du CORE du 10/12/2026, 21,50 € → 22,00 €, frais 3,80 € → 5,00 €' === $entry->getMessage()));
    }

    public function testSansSaisieLaRepartitionDesFraisEstGardee(): void
    {
        $lines = $this->coreLines();
        $this->manualTrade->sellCore($this->plan, $this->sale(120, 21.5));

        $this->corrector->correct($this->saleOf($lines[0]), 22.0);

        self::assertSame(['3.17', '0.63'], array_map(fn (Line $line): string => $this->saleOf($line)->getFees(), $lines));
    }

    /**
     * Même jour, même origine et même prix : seule l'exposition distingue les deux ordres.
     */
    public function testDeuxOrdresDuMemeJourRestentDistincts(): void
    {
        $this->coreLines();
        $this->manualTrade->sellCore($this->plan, $this->sale(10, 21.5));
        $this->manualTrade->sellCore($this->plan, $this->sale(100, 21.5));
        $sales = array_values(array_filter(self::getContainer()->get(ExecutionRepository::class)->findChronological($this->plan), static fn (Execution $sale): bool => ExecutionSide::SELL === $sale->getSide()));
        self::assertSame([10, 90, 10], array_map(static fn (Execution $sale): ?int => $sale->getQuantity(), $sales));

        self::assertSame([$sales[0]], $this->corrector->findOrder($sales[0]));
        self::assertSame([$sales[1], $sales[2]], $this->corrector->findOrder($sales[2]));

        $this->corrector->correct($sales[0], 22.0);

        self::assertSame(['22.0000', '21.5000', '21.5000'], array_map(static fn (Execution $sale): ?string => $sale->getPrice(), $sales));
    }

    /**
     * @return iterable<string, array{float, float|null, string}>
     */
    public static function invalidCorrections(): iterable
    {
        yield 'prix nul' => [0.0, null, 'Le prix doit être supérieur à zéro.'];
        yield 'frais négatifs' => [22.0, -1.0, 'Les frais ne peuvent pas être négatifs.'];
        yield 'rien ne change' => [21.5, 1.90, 'Ce prix et ces frais sont déjà ceux qui sont enregistrés.'];
        // 7 500 − 800 + 860 − 1,90 € d'espèces
        yield 'espèces insuffisantes' => [21.5, 8000.0, 'Espèces insuffisantes : 7 558,10 € disponibles, et cette correction en retire 7 998,10 €.'];
    }

    #[DataProvider('invalidCorrections')]
    public function testRefuseUneCorrectionIncoherente(float $price, ?float $fees, string $message): void
    {
        $sale = $this->tradingSale();

        try {
            $this->corrector->correct($sale, $price, $fees);
            self::fail('La correction aurait dû être refusée.');
        } catch (\DomainException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame(['21.5000', '1.90', '58.10'], [$sale->getPrice(), $sale->getFees(), $sale->getRealizedPnl()]);
    }

    /**
     * 40 parts achetées 20 € et vendues 21,50 €, avec 1,90 € de frais de vente.
     */
    private function tradingSale(): Execution
    {
        $line = $this->buy(40, 20.0);
        $this->manualTrade->sellLine($line, $this->sale(40, 21.5));

        return $this->saleOf($line);
    }

    /**
     * 100 puis 50 parts CORE à 18 €.
     *
     * @return list<Line>
     */
    private function coreLines(): array
    {
        return [$this->buy(100, 18.0, '2026-06-15', true), $this->buy(50, 18.0, '2026-07-01', true)];
    }

    private function buy(int $quantity, float $price, string $date = '2026-10-01', bool $isCore = false): Line
    {
        return $this->manualTrade->addPosition($this->plan, new ManualPosition(new \DateTimeImmutable($date), $quantity, $price, 7800.0, $isCore, fees: 0.0));
    }

    private function sale(int $quantity, float $price): ManualSale
    {
        return new ManualSale(new \DateTimeImmutable('2026-12-10'), $quantity, $price, 8100.0);
    }

    private function saleOf(Line $line): Execution
    {
        foreach ($line->getExecutions() as $execution) {
            if (ExecutionSide::SELL === $execution->getSide()) {
                return $execution;
            }
        }

        throw new \LogicException("La ligne n'a pas de vente.");
    }

    private function valuate(): PlanValuation
    {
        return self::getContainer()->get(PlanValuator::class)->valuate($this->plan, 22.0, new \DateTimeImmutable('2026-12-11'));
    }
}
