<?php

namespace App\Service\KingOfKings;

use App\Entity\KingMatch;
use App\Entity\KingPair;
use App\Entity\KingTournament;

/**
 * Clasificación temporal de un grupo (solo cuentan los partidos finalizados).
 *
 * Orden: victorias, diferencia de juegos, juegos a favor y, si sigue el empate,
 * el desempate manual que decide el administrador.
 */
final class KingStandings
{
    /**
     * @return list<array{
     *     pair: KingPair, played: int, won: int, lost: int,
     *     gamesFor: int, gamesAgainst: int, diff: int,
     *     position: int, tied: bool
     * }>
     */
    public function forGroup(KingTournament $tournament, string $group): array
    {
        $rows = [];
        foreach ($tournament->getPairsInGroup($group) as $pair) {
            $rows[spl_object_id($pair)] = [
                'pair' => $pair,
                'played' => 0,
                'won' => 0,
                'lost' => 0,
                'gamesFor' => 0,
                'gamesAgainst' => 0,
                'diff' => 0,
                'position' => 0,
                'tied' => false,
            ];
        }

        $matches = $tournament->getMatchesByPhase(KingMatch::PHASE_GROUP, $group);
        $complete = $matches !== [];

        foreach ($matches as $match) {
            if (!$match->isFinished()) {
                $complete = false;
                continue;
            }

            $p1 = $match->getPair1();
            $p2 = $match->getPair2();
            if ($p1 === null || $p2 === null || !isset($rows[spl_object_id($p1)], $rows[spl_object_id($p2)])) {
                continue;
            }

            $k1 = spl_object_id($p1);
            $k2 = spl_object_id($p2);
            $g1 = $match->getGames(1);
            $g2 = $match->getGames(2);

            ++$rows[$k1]['played'];
            ++$rows[$k2]['played'];
            $rows[$k1]['gamesFor'] += $g1;
            $rows[$k1]['gamesAgainst'] += $g2;
            $rows[$k2]['gamesFor'] += $g2;
            $rows[$k2]['gamesAgainst'] += $g1;

            $winnerSide = $match->getWinnerSide();
            if ($winnerSide === 1) {
                ++$rows[$k1]['won'];
                ++$rows[$k2]['lost'];
            } elseif ($winnerSide === 2) {
                ++$rows[$k2]['won'];
                ++$rows[$k1]['lost'];
            }
        }

        foreach ($rows as &$row) {
            $row['diff'] = $row['gamesFor'] - $row['gamesAgainst'];
        }
        unset($row);

        $rows = array_values($rows);
        usort($rows, static function (array $a, array $b): int {
            return [$b['won'], $b['diff'], $b['gamesFor'], $b['pair']->getTiebreak(), $a['pair']->getId()]
                <=> [$a['won'], $a['diff'], $a['gamesFor'], $a['pair']->getTiebreak(), $b['pair']->getId()];
        });

        foreach ($rows as $i => &$row) {
            $row['position'] = $i + 1;
        }
        unset($row);

        // Empate total sin resolver (solo tiene sentido avisar con el grupo terminado)
        if ($complete) {
            foreach ($rows as $i => $row) {
                foreach ($rows as $j => $other) {
                    if ($i !== $j
                        && $row['won'] === $other['won']
                        && $row['diff'] === $other['diff']
                        && $row['gamesFor'] === $other['gamesFor']
                        && $row['pair']->getTiebreak() === $other['pair']->getTiebreak()
                    ) {
                        $rows[$i]['tied'] = true;
                        break;
                    }
                }
            }
        }

        return $rows;
    }

    /** ¿Están terminados todos los partidos del grupo (y existen)? */
    public function isGroupComplete(KingTournament $tournament, string $group): bool
    {
        $matches = $tournament->getMatchesByPhase(KingMatch::PHASE_GROUP, $group);
        if ($matches === []) {
            return false;
        }

        foreach ($matches as $match) {
            if (!$match->isFinished()) {
                return false;
            }
        }

        return true;
    }
}
