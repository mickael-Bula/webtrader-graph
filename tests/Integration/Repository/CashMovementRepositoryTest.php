<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\CashMovement;
use App\Entity\Portfolio;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\CashMovementType;
use App\Repository\CashMovementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CashMovementRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private CashMovementRepository $repository;
    private Portfolio $portfolio;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(CashMovementRepository::class);
        $this->portfolio = $this->addPortfolio('trader@example.com');
    }

    public function testFindFlowsBetweenExclutLaDateDeDepartEtInclutCelleDeFin(): void
    {
        $this->move($this->portfolio, CashMovementType::DEPOSIT, '1000.00', '2026-12-01');
        $this->move($this->portfolio, CashMovementType::WITHDRAWAL, '300.50', '2026-12-04');
        $this->move($this->portfolio, CashMovementType::DEPOSIT, '200.00', '2026-12-10');
        $this->move($this->portfolio, CashMovementType::DEPOSIT, '9999.00', '2026-12-11');
        $this->entityManager->flush();

        $flows = $this->repository->findFlowsBetween($this->portfolio, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-10'));

        self::assertSame(
            [['2026-12-04', -300.5], ['2026-12-10', 200.0]],
            array_map(static fn (array $flow): array => [$flow['date']->format('Y-m-d'), $flow['amount']], $flows),
        );
    }

    public function testFindFlowsBetweenIgnoreLesAutresPortefeuilles(): void
    {
        $other = $this->addPortfolio('autre@example.com');
        $this->move($other, CashMovementType::DEPOSIT, '500.00', '2026-12-05');
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findFlowsBetween($this->portfolio, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31')));
    }

    private function addPortfolio(string $email): Portfolio
    {
        $user = (new User())->setEmail($email)->setPassword('inutilisé');
        $portfolio = (new Portfolio())->setName('Portefeuille')->setInitialCapital('10000.00')->setAccountType(AccountType::PEA);
        $user->addPortfolio($portfolio);
        $this->entityManager->persist($user);
        $this->entityManager->persist($portfolio);

        return $portfolio;
    }

    private function move(Portfolio $portfolio, CashMovementType $type, string $amount, string $date): void
    {
        $this->entityManager->persist(
            (new CashMovement())->setPortfolio($portfolio)->setType($type)->setAmount($amount)->setValueDate(new \DateTimeImmutable($date)),
        );
    }
}
