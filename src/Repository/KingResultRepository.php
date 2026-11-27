<?php

namespace App\Repository;

use App\Entity\KingResult;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KingResult>
 */
class KingResultRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KingResult::class);
    }

    /**
     * Ranking general: suma de puntos de los torneos finalizados, por jugador.
     * Solo aparecen jugadores que han jugado (y finalizado) al menos un torneo.
     *
     * @return list<array{playerId:int, name:string, points:int, tournaments:int, wins:int}>
     */
    public function findRankingRows(): array
    {
        $rows = $this->createQueryBuilder('r')
            ->select('p.id AS playerId', 'u.name AS name', 'SUM(r.points) AS points', 'COUNT(r.id) AS tournaments')
            ->addSelect("SUM(CASE WHEN r.placement = '1' THEN 1 ELSE 0 END) AS wins")
            ->join('r.player', 'p')
            ->join('p.user', 'u')
            ->join('r.tournament', 't')
            ->where('t.finishedAt IS NOT NULL')
            ->groupBy('p.id', 'u.name')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'playerId' => (int) $row['playerId'],
            'name' => (string) ($row['name'] ?? ''),
            'points' => (int) $row['points'],
            'tournaments' => (int) $row['tournaments'],
            'wins' => (int) $row['wins'],
        ], $rows);
    }
}
