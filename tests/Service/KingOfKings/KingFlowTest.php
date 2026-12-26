<?php

namespace App\Tests\Service\KingOfKings;

use App\Entity\KingMatch;
use App\Entity\KingPair;
use App\Entity\KingPlayer;
use App\Entity\KingResult;
use App\Entity\KingTournament;
use App\Entity\User;
use App\Service\KingOfKings\KingException;
use App\Service\KingOfKings\KingFlow;
use App\Service\KingOfKings\KingRanking;
use App\Service\KingOfKings\KingStandings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas de la lógica de Rey de Reyes sin base de datos (EntityManager de mentira).
 */
class KingFlowTest extends TestCase
{
    private KingFlow $flow;
    private KingStandings $standings;
    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->standings = new KingStandings();
        $this->flow = new KingFlow($this->createStub(EntityManagerInterface::class), $this->standings);
        $this->nextId = 1;
    }

    // ---- Parejas y grupos ----------------------------------------------

    public function testNoSePuedeRepetirJugadorNiPasarDeDieciseisParejas(): void
    {
        $t = $this->tournament();
        $players = $this->players(34);

        $this->flow->addPair($t, $players[0], $players[1]);

        try {
            $this->flow->addPair($t, $players[1], $players[2]);
            $this->fail('Debería rechazar un jugador que ya está en otra pareja');
        } catch (KingException $e) {
            $this->assertStringContainsString('ya está en otra pareja', $e->getMessage());
        }

        try {
            $this->flow->addPair($t, $players[2], $players[2]);
            $this->fail('Debería rechazar una pareja con el mismo jugador dos veces');
        } catch (KingException $e) {
            $this->assertStringContainsString('dos jugadores distintos', $e->getMessage());
        }

        for ($i = 1; $i < 16; ++$i) {
            $this->flow->addPair($t, $players[$i * 2], $players[$i * 2 + 1]);
        }
        $this->assertCount(16, $t->getPairs());

        $this->expectException(KingException::class);
        $this->flow->addPair($t, $players[32], $players[33]);
    }

    public function testGenerarPartidosExigeCuatroParejasPorGrupo(): void
    {
        $t = $this->tournamentWithPairs(assignGroups: false);
        $pairs = $t->getPairs()->toArray();

        // Sin grupos asignados
        $this->assertThrowsKing(fn () => $this->flow->generateGroupMatches($t));

        // 4 en A pero solo 3 en B (la octava sin grupo)
        for ($i = 0; $i < 7; ++$i) {
            $this->flow->setGroup($t, $pairs[$i], $i < 4 ? 'A' : 'B');
        }
        $this->assertThrowsKing(fn () => $this->flow->generateGroupMatches($t));
        $this->assertFalse($t->hasGroupMatches());

        // Con 4 y 4 sí
        $this->flow->setGroup($t, $pairs[7], 'B');
        $this->flow->generateGroupMatches($t);
        $this->assertTrue($t->hasGroupMatches());
    }

    public function testUnGrupoNoAdmiteMasDeOchoParejas(): void
    {
        $t = $this->tournament();
        $players = $this->players(18);
        for ($i = 0; $i < 9; ++$i) {
            $pair = $this->flow->addPair($t, $players[$i * 2], $players[$i * 2 + 1]);
            $this->setId($pair);
        }
        $pairs = $t->getPairs()->toArray();
        for ($i = 0; $i < 8; ++$i) {
            $this->flow->setGroup($t, $pairs[$i], 'A');
        }
        $this->assertThrowsKing(fn () => $this->flow->setGroup($t, $pairs[8], 'A'));
    }

    public function testDoceParejasDanSeisPorGrupoCincoRondasYCincoPartidosPorPareja(): void
    {
        $t = $this->tournamentWithPairs(count: 12);
        $this->flow->generateGroupMatches($t);

        foreach (['A', 'B'] as $group) {
            $matches = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, $group);
            $this->assertCount(15, $matches);

            $plays = [];
            $seen = [];
            foreach ($matches as $m) {
                $ids = [$m->getPair1()->getId(), $m->getPair2()->getId()];
                sort($ids);
                $seen[implode('-', $ids)] = true;
                foreach ($ids as $id) {
                    $plays[$id] = ($plays[$id] ?? 0) + 1;
                }
                // Una pareja no juega dos veces en la misma ronda
                $rounds[$group][$t->getRoundOf($m)][] = $ids[0];
                $rounds[$group][$t->getRoundOf($m)][] = $ids[1];
            }
            $this->assertCount(15, $seen); // todos contra todos, sin repetir
            $this->assertSame([5, 5, 5, 5, 5, 5], array_values($plays));
            $this->assertCount(5, $rounds[$group]);
            foreach ($rounds[$group] as $ids) {
                $this->assertCount(6, array_unique($ids));
            }
        }
    }

    public function testGruposDesiguales(): void
    {
        $t = $this->tournamentWithPairs(count: 10, assignGroups: false);
        $pairs = $t->getPairs()->toArray();
        for ($i = 0; $i < 10; ++$i) {
            $this->flow->setGroup($t, $pairs[$i], $i < 6 ? 'A' : 'B'); // 6 y 4
        }
        $this->assertThrowsKing(fn () => $this->flow->generateGroupMatches($t));

        $this->flow->setGroup($t, $pairs[5], 'B'); // 5 y 5
        $this->flow->generateGroupMatches($t);
        $this->assertCount(10, $t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'A'));
        $this->assertSame(5, $t->getRoundOf(array_slice($t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'A'), -1)[0]));
    }

    public function testSeGeneranSeisPartidosPorGrupoYCadaParejaJuegaTres(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);

        foreach (['A', 'B'] as $group) {
            $matches = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, $group);
            $this->assertCount(6, $matches);

            $plays = [];
            foreach ($matches as $m) {
                $this->assertSame($group === 'A' ? 'Pista 1' : 'Pista 2', $m->getCourt());
                $plays[$m->getPair1()->getId()] = ($plays[$m->getPair1()->getId()] ?? 0) + 1;
                $plays[$m->getPair2()->getId()] = ($plays[$m->getPair2()->getId()] ?? 0) + 1;
            }
            $this->assertCount(4, $plays);
            $this->assertSame([3, 3, 3, 3], array_values($plays));
        }
        $this->assertCount(12, $t->getMatches());

        // No se puede volver a generar ni mover parejas una vez generados
        $this->assertThrowsKing(fn () => $this->flow->generateGroupMatches($t));
        $this->assertThrowsKing(fn () => $this->flow->setGroup($t, $t->getPairs()->first(), 'B'));
    }

    // ---- Resultados ----------------------------------------------------

    public function testValidacionesDelMarcador(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        $m = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'A')[0];

        // Sin resultado no se puede finalizar
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 0, 'g2' => 0]], true));
        // Un set empatado no se puede finalizar
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 4, 'g2' => 4]], true));
        // Fuera de rango
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 8, 'g2' => 1]], false));
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 'x', 'g2' => 1]], false));
        // Set vacío entre medias
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 6, 'g2' => 4], ['g1' => 0, 'g2' => 0], ['g1' => 6, 'g2' => 2]], false));
        // Sets igualados 1-1 no dan ganador
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 6, 'g2' => 4], ['g1' => 3, 'g2' => 6]], true));

        // Guardar marcador en directo: empatado está permitido mientras no se finalice
        $this->flow->saveMatch($m, new \DateTimeImmutable('10:30'), 'Pista 2', [['g1' => 4, 'g2' => 4]], false);
        $this->assertSame(KingMatch::STATUS_LIVE, $m->getStatus());
        $this->assertSame('Pista 2', $m->getCourt());
        $this->assertSame('10:30', $m->getStartTime()->format('H:i'));

        // Tiebreak: 5-4 y finalizar
        $this->flow->saveMatch($m, null, 'Pista 2', [['g1' => 5, 'g2' => 4]], true);
        $this->assertSame(KingMatch::STATUS_FINISHED, $m->getStatus());
        $this->assertSame(1, $m->getWinnerSide());
        $this->assertSame($m->getPair1(), $m->getWinner());
        $this->assertSame($m->getPair2(), $m->getLoser());

        // Un partido finalizado no se edita sin reabrirlo
        $this->assertThrowsKing(fn () => $this->flow->saveMatch($m, null, null, [['g1' => 6, 'g2' => 0]], true));

        $this->flow->reopenMatch($m);
        $this->assertSame(KingMatch::STATUS_LIVE, $m->getStatus());
    }

    public function testVariosSetsGanaQuienGanaMasSetsYLosSetsFinalesVaciosSeIgnoran(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        $m = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'B')[0];

        $this->flow->saveMatch($m, null, null, [
            ['g1' => 6, 'g2' => 4],
            ['g1' => 3, 'g2' => 6],
            ['g1' => 7, 'g2' => 5],
            ['g1' => 0, 'g2' => 0], // fila sin rellenar
        ], true);

        $this->assertCount(3, $m->getSets());
        $this->assertSame('6-4 / 3-6 / 7-5', $m->getScoreText());
        $this->assertSame(2, $m->getSetsWon(1));
        $this->assertSame(16, $m->getGames(1));
        $this->assertSame(15, $m->getGames(2));
        $this->assertSame(1, $m->getWinnerSide());
    }

    public function testLosPartidosDeGrupoSeOrdenanPorHoraYLosQueNoTienenHoraAlFinal(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        $m = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'A'); // slots 1..6

        // Sin horas: orden de ronda
        $this->assertSame([1, 2, 3, 4, 5, 6], array_map(static fn (KingMatch $x): int => $x->getSlot(), $t->getGroupMatchesByTime('A')));

        $this->flow->saveMatch($m[4], new \DateTimeImmutable('10:00'), 'Pista 1', [], false); // slot 5 a las 10:00
        $this->flow->saveMatch($m[1], new \DateTimeImmutable('09:30'), 'Pista 1', [], false); // slot 2 a las 09:30
        $this->flow->saveMatch($m[0], new \DateTimeImmutable('10:00'), 'Pista 1', [], false); // slot 1 a las 10:00 (empata con slot 5)

        // Con hora primero (09:30, 10:00 por ronda, 10:00), después los que no tienen hora por ronda
        $this->assertSame([2, 1, 5, 3, 4, 6], array_map(static fn (KingMatch $x): int => $x->getSlot(), $t->getGroupMatchesByTime('A')));
        // El otro grupo no se ve afectado
        $this->assertSame([1, 2, 3, 4, 5, 6], array_map(static fn (KingMatch $x): int => $x->getSlot(), $t->getGroupMatchesByTime('B')));
    }

    // ---- Clasificación ---------------------------------------------------

    public function testClasificacionOrdenaPorVictoriasDiferenciaYJuegosAFavor(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        [$p0, $p1, $p2, $p3] = $t->getPairsInGroup('A');

        // p0 gana a p1 6-0; p2 gana a p3 6-5; p0 pierde con p2 4-6 ... se montan 6 partidos a mano
        $this->play($t, 'A', $p0, $p1, 6, 0);
        $this->play($t, 'A', $p2, $p3, 6, 5);
        $this->play($t, 'A', $p0, $p2, 6, 4);
        $this->play($t, 'A', $p1, $p3, 6, 3);
        $this->play($t, 'A', $p0, $p3, 3, 6);
        $this->play($t, 'A', $p1, $p2, 2, 6);

        $rows = $this->standings->forGroup($t, 'A');
        // p0: 2V (6-0, 6-4), 1D (3-6) -> GF 15 GC 10 dif +5
        // p2: 2V (6-5, 6-4... gana a p3 y p1) y pierde con p0 -> V = 2 (p3, p1), GF 6+4+6=16 GC 5+6+2=13 dif +3
        // p3: gana a p0 (6-3), pierde con p2 (5-6) y p1 (3-6) -> 1V
        // p1: gana a p3 (6-3), pierde con p0 y p2 -> 1V
        $this->assertSame([$p0, $p2], [$rows[0]['pair'], $rows[1]['pair']]);
        $this->assertSame(2, $rows[0]['won']);
        $this->assertSame(5, $rows[0]['diff']);
        $this->assertSame(3, $rows[1]['diff']);
        $this->assertTrue($this->standings->isGroupComplete($t, 'A'));
        $this->assertFalse($this->standings->isGroupComplete($t, 'B'));
    }

    public function testEmpateTotalSeMarcaYSeResuelveAMano(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        [$p0, $p1, $p2, $p3] = $t->getPairsInGroup('A');

        // p0 gana a todos; p1, p2 y p3 forman un triángulo (p1>p2>p3>p1) con idénticas estadísticas
        $this->play($t, 'A', $p0, $p1, 6, 4);
        $this->play($t, 'A', $p0, $p2, 6, 4);
        $this->play($t, 'A', $p0, $p3, 6, 4);
        $this->play($t, 'A', $p1, $p2, 6, 4);
        $this->play($t, 'A', $p2, $p3, 6, 4);
        $this->play($t, 'A', $p3, $p1, 6, 4);

        $rows = $this->standings->forGroup($t, 'A');
        $this->assertSame($p0, $rows[0]['pair']);
        $this->assertFalse($rows[0]['tied']);
        $this->assertTrue($rows[1]['tied'] && $rows[2]['tied'] && $rows[3]['tied'], 'Debe avisar del empate total sin resolver');

        // El administrador decide que p3 pasa por delante
        $this->flow->winTiebreak($t, $p3);
        $rows = $this->standings->forGroup($t, 'A');
        $this->assertSame([$p0, $p3], [$rows[0]['pair'], $rows[1]['pair']]);
        $this->assertFalse($rows[1]['tied']);
        $this->assertTrue($rows[2]['tied'] && $rows[3]['tied'], 'p1 y p2 siguen empatados');
    }

    // ---- Torneo completo -------------------------------------------------

    public function testTorneoCompletoDeGruposAFinalYReparteLosPuntos(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);

        [$a0, $a1, $a2, $a3] = $t->getPairsInGroup('A');
        [$b0, $b1, $b2, $b3] = $t->getPairsInGroup('B');

        // No hay semifinales hasta terminar TODOS los partidos de grupo
        $this->assertSame([], $t->getMatchesByPhase(KingMatch::PHASE_SEMIFINAL));

        foreach (['A' => [$a0, $a1, $a2, $a3], 'B' => [$b0, $b1, $b2, $b3]] as $group => $pairs) {
            // El de menor índice siempre gana: p0 3V, p1 2V, p2 1V, p3 0V
            foreach ($t->getMatchesByPhase(KingMatch::PHASE_GROUP, $group) as $match) {
                $i1 = array_search($match->getPair1(), $pairs, true);
                $i2 = array_search($match->getPair2(), $pairs, true);
                $this->flow->saveMatch($match, null, null, [$i1 < $i2 ? ['g1' => 6, 'g2' => 2] : ['g1' => 2, 'g2' => 6]], true);
            }
        }

        // Cruces: 1A-2B y 1B-2A
        $sf1 = $t->findMatch(KingMatch::PHASE_SEMIFINAL, 1);
        $sf2 = $t->findMatch(KingMatch::PHASE_SEMIFINAL, 2);
        $this->assertSame([$a0, $b1], [$sf1->getPair1(), $sf1->getPair2()]);
        $this->assertSame([$b0, $a1], [$sf2->getPair1(), $sf2->getPair2()]);
        $this->assertNull($t->findMatch(KingMatch::PHASE_FINAL, 1));

        // Aún no se puede finalizar el torneo
        $this->assertThrowsKing(fn () => $this->flow->finalizeTournament($t));

        $this->flow->saveMatch($sf1, null, null, [['g1' => 6, 'g2' => 3]], true); // gana a0
        $this->assertNull($t->findMatch(KingMatch::PHASE_FINAL, 1), 'La final espera a la otra semifinal');
        $this->flow->saveMatch($sf2, null, null, [['g1' => 6, 'g2' => 1]], true); // gana b0

        $final = $t->findMatch(KingMatch::PHASE_FINAL, 1);
        $third = $t->findMatch(KingMatch::PHASE_THIRD_PLACE, 1);
        $this->assertSame([$a0, $b0], [$final->getPair1(), $final->getPair2()]);
        $this->assertSame([$b1, $a1], [$third->getPair1(), $third->getPair2()]); // perdedores de cada semi

        // La final se juega a varios sets: 6-4 3-6 7-5 para a0
        $this->flow->saveMatch($final, null, null, [['g1' => 6, 'g2' => 4], ['g1' => 3, 'g2' => 6], ['g1' => 7, 'g2' => 5]], true);
        $this->assertThrowsKing(fn () => $this->flow->finalizeTournament($t), 'Falta el 3º y 4º puesto');
        $this->flow->saveMatch($third, null, null, [['g1' => 2, 'g2' => 6]], true); // gana a1

        $this->flow->finalizeTournament($t);
        $this->assertTrue($t->isFinished());

        $points = [];
        foreach ($t->getResults() as $r) {
            $points[$r->getPlayer()->getName()] = [$r->getPoints(), $r->getPlacement()];
        }
        $this->assertCount(16, $points);
        $expected = [
            [$a0, 100, '1'], [$b0, 75, '2'], [$a1, 50, '3'], [$b1, 40, '4'],
            [$a2, 30, 'G3'], [$b2, 30, 'G3'], [$a3, 20, 'G4'], [$b3, 20, 'G4'],
        ];
        foreach ($expected as [$pair, $pts, $placement]) {
            foreach ($pair->getPlayers() as $player) {
                $this->assertSame([$pts, $placement], $points[$player->getName()], $pair->getName());
            }
        }
        $this->assertSame(730, array_sum(array_column($points, 0)));

        // Con el torneo finalizado ya no se toca nada hasta reabrirlo
        $this->assertThrowsKing(fn () => $this->flow->reopenMatch($final));
        $this->flow->reopenTournament($t);
        $this->assertFalse($t->isFinished());
        $this->assertCount(0, $t->getResults());
    }

    public function testReabrirUnPartidoDeGrupoRetiraLaFaseFinalSiNoHaEmpezado(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        $this->finishAllGroupMatches($t);
        $this->assertNotNull($t->findMatch(KingMatch::PHASE_SEMIFINAL, 1));

        $groupMatch = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'A')[0];
        $this->flow->reopenMatch($groupMatch);
        $this->assertSame([], $t->getMatchesByPhase(KingMatch::PHASE_SEMIFINAL));

        // Al volver a finalizarlo reaparecen
        $this->flow->saveMatch($groupMatch, null, null, [['g1' => 6, 'g2' => 2]], true);
        $this->assertNotNull($t->findMatch(KingMatch::PHASE_SEMIFINAL, 1));
    }

    public function testNoSePuedeCorregirUnGrupoSiLaSemifinalYaEmpezo(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        $this->finishAllGroupMatches($t);

        $sf1 = $t->findMatch(KingMatch::PHASE_SEMIFINAL, 1);
        $this->flow->saveMatch($sf1, null, null, [['g1' => 1, 'g2' => 0]], false); // ya hay marcador en directo

        $groupMatch = $t->getMatchesByPhase(KingMatch::PHASE_GROUP, 'A')[0];
        $this->assertThrowsKing(fn () => $this->flow->reopenMatch($groupMatch));
    }

    public function testCambiarUnResultadoActualizaLosCrucesSiLaSiguienteFaseNoHaEmpezado(): void
    {
        $t = $this->tournamentWithPairs();
        $this->flow->generateGroupMatches($t);
        $this->finishAllGroupMatches($t);
        [$a0, $a1] = $t->getPairsInGroup('A');
        $this->assertSame($a0, $t->findMatch(KingMatch::PHASE_SEMIFINAL, 1)->getPair1());

        // a0 pierde su partido contra a1 en vez de ganarlo: a1 pasa a ser primero del grupo A
        $match = $this->findGroupMatch($t, 'A', $a0, $a1);
        $this->flow->reopenMatch($match);
        $inverted = $match->getPair1() === $a0 ? ['g1' => 1, 'g2' => 6] : ['g1' => 6, 'g2' => 1];
        $this->flow->saveMatch($match, null, null, [$inverted], true);

        $this->assertSame($a1, $t->findMatch(KingMatch::PHASE_SEMIFINAL, 1)->getPair1(), '1ºA juega la semifinal 1');
        $this->assertSame($a0, $t->findMatch(KingMatch::PHASE_SEMIFINAL, 2)->getPair2(), '2ºA juega la semifinal 2');
    }

    public function testRankingSumaPuntosYComparteLosPuestosConIgualPuntuacion(): void
    {
        $rows = [
            ['playerId' => 1, 'name' => 'Luis', 'points' => 175, 'tournaments' => 2, 'wins' => 1],
            ['playerId' => 2, 'name' => 'Ana', 'points' => 175, 'tournaments' => 2, 'wins' => 1],
            ['playerId' => 3, 'name' => 'Marta', 'points' => 100, 'tournaments' => 1, 'wins' => 1],
            ['playerId' => 4, 'name' => 'Pepe', 'points' => 20, 'tournaments' => 1, 'wins' => 0],
            ['playerId' => 5, 'name' => 'Álvaro', 'points' => 200, 'tournaments' => 2, 'wins' => 2],
        ];

        $ranked = KingRanking::rank($rows);

        $this->assertSame(['Álvaro', 'Ana', 'Luis', 'Marta', 'Pepe'], array_column($ranked, 'name'));
        $this->assertSame([1, 2, 2, 4, 5], array_column($ranked, 'position'));
    }

    // ---- Utilidades ----------------------------------------------------

    private function assertThrowsKing(callable $fn, string $message = ''): void
    {
        try {
            $fn();
        } catch (KingException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($message !== '' ? $message : 'Debería haber lanzado KingException');
    }

    private function tournament(): KingTournament
    {
        $t = new KingTournament();
        $t->setName('Rey de Reyes Sábado 28 de noviembre');
        $this->setId($t);

        return $t;
    }

    /** @return list<KingPlayer> */
    private function players(int $count): array
    {
        $players = [];
        for ($i = 1; $i <= $count; ++$i) {
            $user = new User();
            $user->setName('Jugador '.$i);
            $this->setId($user);
            $player = (new KingPlayer())->setUser($user);
            $this->setId($player);
            $players[] = $player;
        }

        return $players;
    }

    private function tournamentWithPairs(bool $assignGroups = true, int $count = 8): KingTournament
    {
        $t = $this->tournament();
        $players = $this->players($count * 2);
        for ($i = 0; $i < $count; ++$i) {
            $pair = $this->flow->addPair($t, $players[$i * 2], $players[$i * 2 + 1]);
            $this->setId($pair);
            if ($assignGroups) {
                $this->flow->setGroup($t, $pair, $i < $count / 2 ? 'A' : 'B');
            }
        }

        return $t;
    }

    private function setId(object $entity): void
    {
        $prop = new \ReflectionProperty($entity, 'id');
        $prop->setValue($entity, $this->nextId++);
    }

    private function findGroupMatch(KingTournament $t, string $group, KingPair $x, KingPair $y): KingMatch
    {
        foreach ($t->getMatchesByPhase(KingMatch::PHASE_GROUP, $group) as $m) {
            if (($m->getPair1() === $x && $m->getPair2() === $y) || ($m->getPair1() === $y && $m->getPair2() === $x)) {
                return $m;
            }
        }
        $this->fail('No existe ese partido');
    }

    /** Juega y finaliza el partido de grupo entre $winner y $loser con el marcador indicado (juegos del ganador/perdedor). */
    private function play(KingTournament $t, string $group, KingPair $winner, KingPair $loser, int $winnerGames, int $loserGames): void
    {
        $m = $this->findGroupMatch($t, $group, $winner, $loser);
        $set = $m->getPair1() === $winner
            ? ['g1' => $winnerGames, 'g2' => $loserGames]
            : ['g1' => $loserGames, 'g2' => $winnerGames];
        $this->flow->saveMatch($m, null, null, [$set], true);
    }

    /** Termina todos los grupos con la jerarquía p0 > p1 > p2 > p3. */
    private function finishAllGroupMatches(KingTournament $t): void
    {
        foreach (['A', 'B'] as $group) {
            $pairs = $t->getPairsInGroup($group);
            foreach ($t->getMatchesByPhase(KingMatch::PHASE_GROUP, $group) as $match) {
                $i1 = array_search($match->getPair1(), $pairs, true);
                $i2 = array_search($match->getPair2(), $pairs, true);
                $this->flow->saveMatch($match, null, null, [$i1 < $i2 ? ['g1' => 6, 'g2' => 2] : ['g1' => 2, 'g2' => 6]], true);
            }
        }
    }
}
