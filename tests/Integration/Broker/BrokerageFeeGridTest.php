<?php

declare(strict_types=1);

namespace App\Tests\Integration\Broker;

use App\Broker\BrokerageFeeCalculator;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Grille tarifaire du courtier, définie dans config/services.yaml.
 */
final class BrokerageFeeGridTest extends KernelTestCase
{
    #[TestWith([100.0, 0.50], '0,5 % jusqu\'à 198 €')]
    #[TestWith([198.0, 0.99], 'borne de 198 €')]
    #[TestWith([198.01, 0.99], 'au-delà de 198 €')]
    #[TestWith([500.0, 0.99], 'borne de 500 €')]
    #[TestWith([500.01, 1.90], 'au-delà de 500 €')]
    #[TestWith([1000.0, 1.90], 'borne de 1 000 €')]
    #[TestWith([1000.01, 2.90], 'au-delà de 1 000 €')]
    #[TestWith([2000.0, 2.90], 'borne de 2 000 €')]
    #[TestWith([2000.01, 3.80], 'au-delà de 2 000 €')]
    #[TestWith([4400.0, 3.80], 'borne de 4 400 €')]
    #[TestWith([4400.01, 3.96], 'au-delà de 4 400 € : 0,09 %')]
    #[TestWith([10000.0, 9.0], '0,09 % de 10 000 €')]
    #[TestWith([755.04, 1.90], 'ligne de 750 €')]
    public function testAppliqueLaGrilleDuCourtier(float $amount, float $expected): void
    {
        $grid = self::getContainer()->getParameter('app.brokerage_fees');
        self::assertIsList($grid);

        self::assertSame($expected, (new BrokerageFeeCalculator($grid))->calculate($amount));
    }
}
