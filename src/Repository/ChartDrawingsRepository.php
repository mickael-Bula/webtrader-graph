<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ChartDrawings;
use App\Entity\Instrument;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChartDrawings>
 */
class ChartDrawingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChartDrawings::class);
    }

    /**
     * Retourne les tracés d'un utilisateur sur un actif, ou null s'il n'en a jamais enregistré.
     *
     * Une liste vide est différente de null : l'utilisateur a effacé ses tracés.
     */
    public function findForOwner(User $owner, Instrument $instrument): ?ChartDrawings
    {
        return $this->findOneBy(['owner' => $owner, 'instrument' => $instrument]);
    }
}
