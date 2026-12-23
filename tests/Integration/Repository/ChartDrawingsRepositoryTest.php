<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\ChartDrawings;
use App\Entity\Instrument;
use App\Entity\User;
use App\Enum\InstrumentType;
use App\Repository\ChartDrawingsRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ChartDrawingsRepositoryTest extends KernelTestCase
{
    private const SUPPORT = ['id' => 'a', 'type' => 'horizontal', 'price' => 7500.25];
    private const TREND = [
        'id' => 'b',
        'type' => 'trend',
        'points' => [['time' => '2026-12-01', 'price' => 8000.5], ['time' => '2026-12-08', 'price' => 8100.5]],
        'color' => '#FF5252',
        'extendRight' => true,
    ];

    private EntityManagerInterface $entityManager;
    private ChartDrawingsRepository $repository;
    private User $owner;
    private Instrument $cac;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(ChartDrawingsRepository::class);
        $this->owner = $this->addUser('trader@example.com');
        $this->cac = $this->addInstrument('^FCHI');
        $this->entityManager->flush();
    }

    public function testRelitLesTracesDansLeMemeOrdre(): void
    {
        $this->save($this->owner, $this->cac, [self::TREND, self::SUPPORT]);
        $this->entityManager->clear();

        $found = $this->repository->findForOwner($this->owner, $this->cac);

        self::assertNotNull($found);
        // assertEquals : JSONB ne garde pas l'ordre des clés d'un tracé
        self::assertEquals([self::TREND, self::SUPPORT], $found->getDrawings());
        self::assertSame(1, $found->getVersion());
    }

    public function testRetourneNullSansEnregistrement(): void
    {
        self::assertNull($this->repository->findForOwner($this->owner, $this->cac));
    }

    public function testUneListeVideEstUnEnregistrement(): void
    {
        $this->save($this->owner, $this->cac, []);
        $this->entityManager->clear();

        $found = $this->repository->findForOwner($this->owner, $this->cac);

        self::assertNotNull($found);
        self::assertSame([], $found->getDrawings());
    }

    public function testIgnoreLesAutresUtilisateursEtLesAutresActifs(): void
    {
        $this->save($this->addUser('autre@example.com'), $this->cac, [self::SUPPORT]);
        $this->save($this->owner, $this->addInstrument('LVC.PA'), [self::SUPPORT]);

        self::assertNull($this->repository->findForOwner($this->owner, $this->cac));
    }

    public function testChaqueEnregistrementAugmenteLaRevision(): void
    {
        $chartDrawings = $this->save($this->owner, $this->cac, [self::SUPPORT]);
        self::assertSame(1, $chartDrawings->getVersion());

        $chartDrawings->setDrawings([self::SUPPORT, self::TREND]);
        $this->entityManager->flush();

        self::assertSame(2, $chartDrawings->getVersion());
    }

    public function testRefuseDeuxListesPourLeMemeActif(): void
    {
        $this->save($this->owner, $this->cac, [self::SUPPORT]);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->save($this->owner, $this->cac, [self::TREND]);
    }

    /**
     * @param list<array<string, mixed>> $drawings
     */
    private function save(User $owner, Instrument $instrument, array $drawings): ChartDrawings
    {
        $chartDrawings = (new ChartDrawings())->setOwner($owner)->setInstrument($instrument)->setDrawings($drawings);
        $this->entityManager->persist($chartDrawings);
        $this->entityManager->flush();

        return $chartDrawings;
    }

    private function addUser(string $email): User
    {
        $user = (new User())->setEmail($email)->setPassword('inutilisé');
        $this->entityManager->persist($user);

        return $user;
    }

    private function addInstrument(string $symbol): Instrument
    {
        $instrument = (new Instrument())->setSymbol($symbol)->setName($symbol)->setType(InstrumentType::INDEX);
        $this->entityManager->persist($instrument);

        return $instrument;
    }
}
