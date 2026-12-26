<?php

namespace App\Service\KingOfKings;

use App\Entity\KingMatch;
use App\Entity\KingPair;
use App\Entity\KingPlayer;
use App\Entity\KingResult;
use App\Entity\KingSet;
use App\Entity\KingTournament;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reglas del torneo Rey de Reyes: parejas, grupos, partidos, avance a la fase final
 * y reparto de puntos al finalizar.
 *
 * Todos los métodos públicos que modifican datos hacen flush al terminar y lanzan
 * KingException (mensaje en español) cuando la acción no está permitida.
 */
class KingFlow
{
    /** Puntos por jugador según la posición final en el torneo. */
    public const POINTS = [
        KingResult::PLACEMENT_FIRST => 100,
        KingResult::PLACEMENT_SECOND => 75,
        KingResult::PLACEMENT_THIRD => 50,
        KingResult::PLACEMENT_FOURTH => 40,
        KingResult::PLACEMENT_GROUP_THIRD => 30,
        KingResult::PLACEMENT_GROUP_FOURTH => 20,
    ];

    /** Puntos de quien acaba 4º o peor en su grupo (G4, G5, G6...). */
    public const POINTS_GROUP_REST = 20;

    public const MAX_SETS = 5;
    public const MAX_GAMES = 7;
    public const COURTS = ['Pista 1', 'Pista 2', 'Pista 3', 'Pista 4'];

    /** Pistas por defecto: grupo A en la 1 y grupo B en la 2. */
    private const GROUP_COURT = ['A' => 'Pista 1', 'B' => 'Pista 2'];

    /** Fases que dependen de cada una (si están empezadas no se puede cambiar la anterior). */
    private const DOWNSTREAM = [
        KingMatch::PHASE_GROUP => [KingMatch::PHASE_SEMIFINAL, KingMatch::PHASE_FINAL, KingMatch::PHASE_THIRD_PLACE],
        KingMatch::PHASE_SEMIFINAL => [KingMatch::PHASE_FINAL, KingMatch::PHASE_THIRD_PLACE],
        KingMatch::PHASE_FINAL => [],
        KingMatch::PHASE_THIRD_PLACE => [],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly KingStandings $standings,
    ) {
    }

    // ---- Parejas y grupos ----------------------------------------------

    public function addPair(KingTournament $tournament, KingPlayer $player1, KingPlayer $player2): KingPair
    {
        $this->assertOpen($tournament);
        $this->assertNoGroupMatches($tournament, 'No se pueden añadir parejas: ya se generaron los partidos de grupo.');

        if ($player1 === $player2) {
            throw new KingException('Elige dos jugadores distintos para la pareja.');
        }
        if ($tournament->getPairs()->count() >= KingTournament::MAX_PAIRS) {
            throw new KingException('El torneo ya tiene '.KingTournament::MAX_PAIRS.' parejas.');
        }
        foreach ([$player1, $player2] as $player) {
            if ($tournament->hasPlayer($player)) {
                throw new KingException($player->getName().' ya está en otra pareja de este torneo.');
            }
        }

        $pair = (new KingPair())->setPlayer1($player1)->setPlayer2($player2);
        $tournament->addPair($pair);
        $this->em->persist($pair);
        $this->em->flush();

        return $pair;
    }

    public function removePair(KingTournament $tournament, KingPair $pair): void
    {
        $this->assertOpen($tournament);
        $this->assertNoGroupMatches($tournament, 'No se pueden quitar parejas: ya se generaron los partidos de grupo.');

        $tournament->removePair($pair);
        $this->em->remove($pair);
        $this->em->flush();
    }

    public function setGroup(KingTournament $tournament, KingPair $pair, ?string $group): void
    {
        $this->assertOpen($tournament);
        $this->assertNoGroupMatches($tournament, 'No se puede cambiar de grupo: ya se generaron los partidos de grupo.');

        if ($group !== null && !in_array($group, KingTournament::GROUPS, true)) {
            throw new KingException('Grupo no válido.');
        }

        if ($group !== null && $pair->getGroupName() !== $group) {
            $others = array_filter(
                $tournament->getPairsInGroup($group),
                static fn (KingPair $p): bool => $p !== $pair,
            );
            if (count($others) >= KingTournament::MAX_PAIRS_PER_GROUP) {
                throw new KingException('El grupo '.$group.' ya tiene '.KingTournament::MAX_PAIRS_PER_GROUP.' parejas (máximo).');
            }
        }

        $pair->setGroupName($group);
        $this->em->flush();
    }

    // ---- Fase de grupos ------------------------------------------------

    /**
     * Crea los partidos de cada grupo (liguilla a una vuelta: todas contra todas, por rondas).
     * Los dos grupos deben tener el mismo número de parejas; las rondas salen solas de ese número.
     */
    public function generateGroupMatches(KingTournament $tournament): void
    {
        $this->assertOpen($tournament);
        $this->assertNoGroupMatches($tournament, 'Los partidos de grupo ya están generados.');

        $counts = [];
        foreach (KingTournament::GROUPS as $group) {
            $counts[$group] = count($tournament->getPairsInGroup($group));
        }
        if ($tournament->getPairs()->count() !== array_sum($counts)) {
            throw new KingException('Asigna todas las parejas a un grupo (A o B).');
        }
        if (count(array_unique($counts)) !== 1) {
            throw new KingException(sprintf(
                'Los dos grupos deben tener las mismas parejas (ahora: A=%d, B=%d).',
                $counts['A'],
                $counts['B'],
            ));
        }
        if ($tournament->getBalancedGroupSize() === null) {
            throw new KingException('Cada grupo necesita al menos '.KingTournament::MIN_PAIRS_PER_GROUP.' parejas.');
        }

        foreach (KingTournament::GROUPS as $group) {
            $pairs = $tournament->getPairsInGroup($group);
            $slot = 0;
            foreach (self::roundRobin(count($pairs)) as $round) {
                foreach ($round as [$a, $b]) {
                    $match = (new KingMatch())
                        ->setPhase(KingMatch::PHASE_GROUP)
                        ->setGroupName($group)
                        ->setSlot(++$slot)
                        ->setPair1($pairs[$a])
                        ->setPair2($pairs[$b])
                        ->setCourt(self::GROUP_COURT[$group]);
                    $tournament->addMatch($match);
                    $this->em->persist($match);
                }
            }
        }

        $this->em->flush();
    }

    /**
     * Calendario de una liguilla a una vuelta (método del círculo): lista de rondas, cada una con
     * los cruces [i, j] entre índices de pareja. Con número impar una pareja descansa en cada ronda.
     *
     * @return list<list<array{0:int, 1:int}>>
     */
    public static function roundRobin(int $size): array
    {
        $teams = range(0, $size - 1);
        if ($size % 2 === 1) {
            $teams[] = null; // descanso
        }
        $n = count($teams);

        $rounds = [];
        for ($r = 0; $r < $n - 1; ++$r) {
            $round = [];
            for ($i = 0; $i < intdiv($n, 2); ++$i) {
                $a = $teams[$i];
                $b = $teams[$n - 1 - $i];
                if ($a !== null && $b !== null) {
                    $round[] = [min($a, $b), max($a, $b)];
                }
            }
            $rounds[] = $round;
            // Rotación: el primero fijo, el último pasa a la segunda posición
            array_splice($teams, 1, 0, [array_pop($teams)]);
        }

        return $rounds;
    }

    /** Borra todos los partidos (y desempates) para poder cambiar parejas/grupos. */
    public function resetMatches(KingTournament $tournament): void
    {
        $this->assertOpen($tournament);

        foreach ($tournament->getMatches() as $match) {
            if ($match->isStarted()) {
                throw new KingException('Hay partidos ya empezados; no se puede reiniciar el cuadro.');
            }
        }

        foreach ($tournament->getMatches()->toArray() as $match) {
            $tournament->removeMatch($match);
            $this->em->remove($match);
        }
        foreach ($tournament->getPairs() as $pair) {
            $pair->setTiebreak(0);
        }

        $this->em->flush();
    }

    /**
     * Guarda hora, pista y marcador de un partido. Con $finish = true además lo da por terminado
     * (exige un ganador) y hace avanzar el cuadro.
     *
     * @param array<int|string, array{g1?: mixed, g2?: mixed}> $sets
     */
    public function saveMatch(
        KingMatch $match,
        ?\DateTimeImmutable $startTime,
        ?string $court,
        array $sets,
        bool $finish,
    ): void {
        $tournament = $this->tournamentOf($match);
        $this->assertOpen($tournament);

        if ($match->isFinished()) {
            throw new KingException('El partido ya está finalizado. Reábrelo para corregirlo.');
        }
        if ($match->getPair1() === null || $match->getPair2() === null) {
            throw new KingException('Este partido todavía no tiene las dos parejas.');
        }

        $clean = $this->normalizeSets($sets);

        if ($finish) {
            if ($clean === []) {
                throw new KingException('Introduce el resultado antes de finalizar el partido.');
            }
            $won1 = 0;
            $won2 = 0;
            foreach ($clean as [$g1, $g2]) {
                if ($g1 === $g2) {
                    throw new KingException('Un set no puede acabar en empate: ajusta el resultado (por ejemplo 5-4 tras el tiebreak).');
                }
                $g1 > $g2 ? ++$won1 : ++$won2;
            }
            if ($won1 === $won2) {
                throw new KingException('Los sets están igualados: añade otro set o ajusta el resultado para que haya ganador.');
            }
        }

        $match->clearSets();
        foreach ($clean as $i => [$g1, $g2]) {
            $match->addSet(new KingSet($i + 1, $g1, $g2));
        }

        $match->setStartTime($startTime);
        $match->setCourt($court !== null && trim($court) !== '' ? trim($court) : null);
        $match->setStatus(match (true) {
            $finish => KingMatch::STATUS_FINISHED,
            $clean === [] => KingMatch::STATUS_SCHEDULED,
            default => KingMatch::STATUS_LIVE,
        });

        if ($finish) {
            $this->sync($tournament);
        }
        $this->em->flush();
    }

    /** Reabre un partido finalizado para corregir el marcador. */
    public function reopenMatch(KingMatch $match): void
    {
        $tournament = $this->tournamentOf($match);
        $this->assertOpen($tournament);

        if (!$match->isFinished()) {
            throw new KingException('El partido no está finalizado.');
        }
        $this->assertDownstreamNotStarted($tournament, $match->getPhase());

        $match->setStatus($match->getSets()->isEmpty() ? KingMatch::STATUS_SCHEDULED : KingMatch::STATUS_LIVE);
        $this->sync($tournament);
        $this->em->flush();
    }

    /** Resuelve a mano un empate total en el grupo: esta pareja pasa por delante de las empatadas. */
    public function winTiebreak(KingTournament $tournament, KingPair $pair): void
    {
        $this->assertOpen($tournament);
        $this->assertDownstreamNotStarted($tournament, KingMatch::PHASE_GROUP);

        $group = $pair->getGroupName();
        if ($group === null) {
            throw new KingException('La pareja no está en ningún grupo.');
        }

        $max = 0;
        foreach ($tournament->getPairsInGroup($group) as $other) {
            $max = max($max, $other->getTiebreak());
        }
        $pair->setTiebreak($max + 1);

        $this->sync($tournament);
        $this->em->flush();
    }

    // ---- Fase final ----------------------------------------------------

    /**
     * Deja la fase final coherente con los resultados: crea semifinales cuando acaban los grupos,
     * y final + 3º/4º cuando acaban las semifinales. Si un resultado anterior se reabre, retira lo que ya no procede.
     * No hace flush (lo hace quien lo llama).
     */
    public function sync(KingTournament $tournament): void
    {
        $groupMatches = $tournament->getMatchesByPhase(KingMatch::PHASE_GROUP);
        $size = $tournament->getBalancedGroupSize();
        $groupsDone = $size !== null
            && count($groupMatches) === count(KingTournament::GROUPS) * KingTournament::groupMatchCount($size);
        foreach ($groupMatches as $match) {
            $groupsDone = $groupsDone && $match->isFinished();
        }

        if (!$groupsDone) {
            $this->removeMatches($tournament, [KingMatch::PHASE_SEMIFINAL, KingMatch::PHASE_FINAL, KingMatch::PHASE_THIRD_PLACE]);

            return;
        }

        $a = $this->standings->forGroup($tournament, 'A');
        $b = $this->standings->forGroup($tournament, 'B');

        $sf1 = $this->ensureMatch($tournament, KingMatch::PHASE_SEMIFINAL, 1, $a[0]['pair'], $b[1]['pair'], 'Pista 1');
        $sf2 = $this->ensureMatch($tournament, KingMatch::PHASE_SEMIFINAL, 2, $b[0]['pair'], $a[1]['pair'], 'Pista 2');

        if (!$sf1->isFinished() || !$sf2->isFinished()) {
            $this->removeMatches($tournament, [KingMatch::PHASE_FINAL, KingMatch::PHASE_THIRD_PLACE]);

            return;
        }

        $this->ensureMatch($tournament, KingMatch::PHASE_FINAL, 1, $sf1->getWinner(), $sf2->getWinner(), 'Pista 1');
        $this->ensureMatch($tournament, KingMatch::PHASE_THIRD_PLACE, 1, $sf1->getLoser(), $sf2->getLoser(), 'Pista 2');
    }

    /** Cierra el torneo y reparte los puntos globales a cada jugador. */
    public function finalizeTournament(KingTournament $tournament): void
    {
        $this->assertOpen($tournament);

        $final = $tournament->findMatch(KingMatch::PHASE_FINAL, 1);
        $third = $tournament->findMatch(KingMatch::PHASE_THIRD_PLACE, 1);
        if ($final === null || $third === null || !$final->isFinished() || !$third->isFinished()) {
            throw new KingException('Termina la final y el partido por el 3º y 4º puesto antes de finalizar el torneo.');
        }

        if (!$tournament->getResults()->isEmpty()) {
            $tournament->clearResults();
            $this->em->flush();
        }

        $this->award($tournament, $final->getWinner(), KingResult::PLACEMENT_FIRST);
        $this->award($tournament, $final->getLoser(), KingResult::PLACEMENT_SECOND);
        $this->award($tournament, $third->getWinner(), KingResult::PLACEMENT_THIRD);
        $this->award($tournament, $third->getLoser(), KingResult::PLACEMENT_FOURTH);

        foreach (KingTournament::GROUPS as $group) {
            $rows = $this->standings->forGroup($tournament, $group);
            foreach (array_slice($rows, 2, null, true) as $i => $row) {
                $this->award($tournament, $row['pair'], KingResult::groupPlacement($i + 1));
            }
        }

        $tournament->setFinishedAt(new \DateTimeImmutable());
        $this->em->flush();
    }

    /** Reabre un torneo finalizado: se retiran sus puntos del ranking general. */
    public function reopenTournament(KingTournament $tournament): void
    {
        if (!$tournament->isFinished()) {
            throw new KingException('El torneo no está finalizado.');
        }

        $tournament->clearResults();
        $tournament->setFinishedAt(null);
        $this->em->flush();
    }

    // ---- Internos ------------------------------------------------------

    private function award(KingTournament $tournament, ?KingPair $pair, string $placement): void
    {
        if ($pair === null) {
            throw new KingException('Falta una pareja para repartir los puntos.');
        }

        foreach ($pair->getPlayers() as $player) {
            $result = (new KingResult())
                ->setPlayer($player)
                ->setPlacement($placement)
                ->setPoints(self::POINTS[$placement] ?? self::POINTS_GROUP_REST);
            $tournament->addResult($result);
            $this->em->persist($result);
        }
    }

    private function ensureMatch(
        KingTournament $tournament,
        string $phase,
        int $slot,
        ?KingPair $pair1,
        ?KingPair $pair2,
        string $court,
    ): KingMatch {
        $match = $tournament->findMatch($phase, $slot);

        if ($match === null) {
            $match = (new KingMatch())
                ->setPhase($phase)
                ->setSlot($slot)
                ->setPair1($pair1)
                ->setPair2($pair2)
                ->setCourt($court);
            $tournament->addMatch($match);
            $this->em->persist($match);

            return $match;
        }

        if ($match->getPair1() !== $pair1 || $match->getPair2() !== $pair2) {
            $match->setPair1($pair1)->setPair2($pair2);
            $match->clearSets();
            $match->setStatus(KingMatch::STATUS_SCHEDULED);
        }

        return $match;
    }

    /** @param list<string> $phases */
    private function removeMatches(KingTournament $tournament, array $phases): void
    {
        foreach ($tournament->getMatches()->toArray() as $match) {
            if (in_array($match->getPhase(), $phases, true)) {
                $tournament->removeMatch($match);
                $this->em->remove($match);
            }
        }
    }

    /**
     * @param array<int|string, array{g1?: mixed, g2?: mixed}> $sets
     *
     * @return list<array{0:int, 1:int}>
     */
    private function normalizeSets(array $sets): array
    {
        $clean = [];
        foreach (array_values($sets) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean[] = [$this->toGames($row['g1'] ?? 0), $this->toGames($row['g2'] ?? 0)];
        }

        // Los sets finales a 0-0 son filas sin rellenar
        while ($clean !== [] && $clean[array_key_last($clean)] === [0, 0]) {
            array_pop($clean);
        }

        foreach ($clean as $set) {
            if ($set === [0, 0]) {
                throw new KingException('Hay un set vacío entre dos sets con resultado.');
            }
        }
        if (count($clean) > self::MAX_SETS) {
            throw new KingException('Máximo '.self::MAX_SETS.' sets por partido.');
        }

        return $clean;
    }

    private function toGames(mixed $value): int
    {
        if ($value === '' || $value === null) {
            return 0;
        }
        if (!is_numeric($value) || (int) $value != $value) {
            throw new KingException('Los juegos deben ser un número entre 0 y '.self::MAX_GAMES.'.');
        }
        $games = (int) $value;
        if ($games < 0 || $games > self::MAX_GAMES) {
            throw new KingException('Los juegos deben estar entre 0 y '.self::MAX_GAMES.'.');
        }

        return $games;
    }

    private function tournamentOf(KingMatch $match): KingTournament
    {
        return $match->getTournament() ?? throw new KingException('El partido no pertenece a ningún torneo.');
    }

    private function assertOpen(KingTournament $tournament): void
    {
        if ($tournament->isFinished()) {
            throw new KingException('El torneo está finalizado. Reábrelo para hacer cambios.');
        }
    }

    private function assertNoGroupMatches(KingTournament $tournament, string $message): void
    {
        if ($tournament->hasGroupMatches()) {
            throw new KingException($message);
        }
    }

    private function assertDownstreamNotStarted(KingTournament $tournament, string $phase): void
    {
        foreach ($tournament->getMatches() as $match) {
            if (in_array($match->getPhase(), self::DOWNSTREAM[$phase], true) && $match->isStarted()) {
                throw new KingException('Hay partidos de la fase siguiente ya empezados; corrígelos antes.');
            }
        }
    }
}
