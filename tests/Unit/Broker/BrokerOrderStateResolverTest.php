<?php

declare(strict_types=1);

namespace App\Tests\Unit\Broker;

use App\Broker\BrokerOrderStateResolver;
use App\Entity\Line;
use App\Enum\BrokerOrderState;
use App\Enum\LineStatus;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Ordre de 39 parts à 19,36 €, renouvelable un mois avant sa fin de validité.
 */
final class BrokerOrderStateResolverTest extends TestCase
{
    private BrokerOrderStateResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new BrokerOrderStateResolver(renewalNoticeMonths: 1);
    }

    public function testUnOrdreJamaisConfirmeEstASaisir(): void
    {
        self::assertSame(BrokerOrderState::TO_PLACE, $this->resolve($this->order(), '2026-12-10'));
    }

    public function testUnOrdreConfirmeEtIdentiqueEstAJour(): void
    {
        self::assertSame(BrokerOrderState::UP_TO_DATE, $this->resolve($this->placedOrder('2027-03-10'), '2026-12-10'));
    }

    #[TestWith(['17.6000', 39], 'limite recalculée')]
    #[TestWith(['19.3600', 43], 'quantité recalculée')]
    public function testUnOrdreRecalculeDepuisSaSaisieEstAModifier(string $limit, int $quantity): void
    {
        $order = $this->placedOrder('2027-03-10')->setVehicleBuyLimit($limit)->setInitialQuantity($quantity);

        self::assertSame(BrokerOrderState::TO_MODIFY, $this->resolve($order, '2026-12-10'));
    }

    /**
     * Valable jusqu'au 10 mars : à renouveler à partir du 10 février.
     */
    #[TestWith(['2027-02-09', BrokerOrderState::UP_TO_DATE])]
    #[TestWith(['2027-02-10', BrokerOrderState::TO_RENEW])]
    #[TestWith(['2027-03-10', BrokerOrderState::TO_RENEW])]
    #[TestWith(['2027-03-11', BrokerOrderState::EXPIRED])]
    public function testLaValiditeDecideDuRenouvellementPuisDeLExpiration(string $date, BrokerOrderState $expected): void
    {
        self::assertSame($expected, $this->resolve($this->placedOrder('2027-03-10'), $date));
    }

    public function testUnOrdreExpireEstASaisirDeNouveauMemeSIlAEteRecalcule(): void
    {
        $order = $this->placedOrder('2026-12-04')->setVehicleBuyLimit('17.6000');

        self::assertSame(BrokerOrderState::EXPIRED, $this->resolve($order, '2026-12-10'));
    }

    public function testUnOrdreSaisiPuisAnnuleParLaStrategieEstAAnnuler(): void
    {
        $order = $this->placedOrder('2027-03-10')->setStatus(LineStatus::CANCELLED);

        self::assertSame(BrokerOrderState::TO_CANCEL, $this->resolve($order, '2026-12-10'));
    }

    public function testUnOrdreAnnuleDejaExpireNAPlusRienAAnnuler(): void
    {
        $order = $this->placedOrder('2026-12-04')->setStatus(LineStatus::CANCELLED);

        self::assertNull($this->resolve($order, '2026-12-10'));
    }

    #[TestWith([LineStatus::RUNNING])]
    #[TestWith([LineStatus::CLOSED])]
    public function testUneLigneAcheteeNEstPlusUnOrdreASuivre(LineStatus $status): void
    {
        self::assertNull($this->resolve($this->placedOrder('2027-03-10')->setStatus($status), '2026-12-10'));
    }

    public function testLaConfirmationDAnnulationOublieLOrdreSaisi(): void
    {
        $order = $this->placedOrder('2027-03-10')->setStatus(LineStatus::CANCELLED)->clearPlacement();

        self::assertNull($this->resolve($order, '2026-12-10'));
        self::assertNull($order->getExpiresAt());
    }

    private function order(): Line
    {
        return (new Line())->setRank(1)->setUnderlyingBuyLimit('7520')->setVehicleBuyLimit('19.3600')->setInitialQuantity(39);
    }

    private function placedOrder(string $expiresAt): Line
    {
        return $this->order()->markPlaced(new \DateTimeImmutable($expiresAt));
    }

    private function resolve(Line $line, string $date): ?BrokerOrderState
    {
        return $this->resolver->resolve($line, new \DateTimeImmutable($date));
    }
}
