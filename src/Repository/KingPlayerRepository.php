<?php

namespace App\Repository;

use App\Entity\KingPair;
use App\Entity\KingPlayer;
use App\Entity\KingResult;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KingPlayer>
 */
class KingPlayerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KingPlayer::class);
    }

    /** @return list<KingPlayer> Jugadores de Rey de Reyes ordenados por nombre. */
    public function findAllByName(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('u')
            ->join('p.user', 'u')
            ->orderBy('u.name', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOneByUser(User $user): ?KingPlayer
    {
        return $this->findOneBy(['user' => $user]);
    }

    /** ¿El jugador ya está en alguna pareja o tiene puntos? (entonces no se puede quitar). */
    public function isInUse(KingPlayer $player): bool
    {
        $em = $this->getEntityManager();

        $pairs = (int) $em->createQuery(
            'SELECT COUNT(pr.id) FROM '.KingPair::class.' pr WHERE pr.player1 = :player OR pr.player2 = :player'
        )->setParameter('player', $player)->getSingleScalarResult();

        $results = (int) $em->createQuery(
            'SELECT COUNT(r.id) FROM '.KingResult::class.' r WHERE r.player = :player'
        )->setParameter('player', $player)->getSingleScalarResult();

        return $pairs + $results > 0;
    }

    /**
     * Usuarios de la base de datos que todavía no están en Rey de Reyes
     * (para el buscador de "añadir jugador existente").
     *
     * @return list<User>
     */
    public function findAvailableUsers(): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.id NOT IN (SELECT IDENTITY(kp.user) FROM '.KingPlayer::class.' kp)')
            ->orderBy('u.name', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
