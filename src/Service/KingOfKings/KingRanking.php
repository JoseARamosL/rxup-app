<?php

namespace App\Service\KingOfKings;

use App\Repository\KingResultRepository;

/**
 * Ranking general de Rey de Reyes: suma de puntos de los torneos finalizados.
 * Un jugador que no juega un sábado mantiene sus puntos; uno nuevo entra al jugar.
 */
class KingRanking
{
    public function __construct(private readonly KingResultRepository $results)
    {
    }

    /**
     * Más puntos primero; a igualdad de puntos, más torneos ganados y luego por nombre.
     * Los jugadores con los mismos puntos comparten posición.
     *
     * @return list<array{position:int, playerId:int, name:string, points:int, tournaments:int, wins:int}>
     */
    public function build(): array
    {
        return self::rank($this->results->findRankingRows());
    }

    /**
     * @param list<array{playerId:int, name:string, points:int, tournaments:int, wins:int}> $rows
     *
     * @return list<array{position:int, playerId:int, name:string, points:int, tournaments:int, wins:int}>
     */
    public static function rank(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => [$b['points'], $b['wins']] <=> [$a['points'], $a['wins']]
            ?: strcasecmp($a['name'], $b['name']));

        $ranked = [];
        $position = 0;
        $previousPoints = null;
        foreach ($rows as $i => $row) {
            if ($row['points'] !== $previousPoints) {
                $position = $i + 1;
                $previousPoints = $row['points'];
            }
            $ranked[] = ['position' => $position] + $row;
        }

        return $ranked;
    }
}
