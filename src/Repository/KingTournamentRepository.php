<?php

namespace App\Repository;

use App\Entity\KingTournament;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KingTournament>
 */
class KingTournamentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KingTournament::class);
    }

    /** @return list<KingTournament> Más recientes primero. */
    public function findAllRecentFirst(): array
    {
        return $this->createQueryBuilder('t')
            ->addSelect('CASE WHEN t.playedOn IS NULL THEN 1 ELSE 0 END AS HIDDEN noDate')
            ->orderBy('noDate', 'ASC') // los torneos sin fecha al final (en PostgreSQL NULL va primero con DESC)
            ->addOrderBy('t.playedOn', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Torneo que se muestra por defecto en la página pública: el último sin finalizar
     * (el que se está jugando o se va a jugar) o, si no hay, el último finalizado.
     */
    public function findCurrent(): ?KingTournament
    {
        $open = $this->createQueryBuilder('t')
            ->andWhere('t.finishedAt IS NULL')
            ->addSelect('CASE WHEN t.playedOn IS NULL THEN 1 ELSE 0 END AS HIDDEN noDate')
            ->orderBy('noDate', 'ASC')
            ->addOrderBy('t.playedOn', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($open instanceof KingTournament) {
            return $open;
        }

        return $this->createQueryBuilder('t')
            ->orderBy('t.finishedAt', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
