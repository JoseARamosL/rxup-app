<?php

namespace App\Controller\Admin;

use App\Entity\KingMatch;
use App\Entity\KingPair;
use App\Entity\KingTournament;
use App\Repository\KingPlayerRepository;
use App\Repository\KingTournamentRepository;
use App\Service\KingOfKings\KingFlow;
use App\Service\KingOfKings\KingStandings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Rey de Reyes (panel admin): torneos de los sábados, parejas, grupos y cierre del torneo.
 */
#[Route('/admin/rey-de-reyes')]
#[IsGranted('ROLE_ADMIN')]
class KingAdminController extends AbstractKingAdminController
{
    public function __construct(
        private readonly KingTournamentRepository $tournaments,
        private readonly KingPlayerRepository $players,
        private readonly KingStandings $standings,
        private readonly KingFlow $flow,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'app_admin_king_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/king/index.html.twig', [
            'tournaments' => $this->tournaments->findAllRecentFirst(),
            'playersCount' => count($this->players->findAll()),
        ]);
    }

    #[Route('/torneos', name: 'app_admin_king_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->assertCsrf($request);

        $name = trim((string) $request->request->get('name'));
        if ($name === '' || mb_strlen($name) > 255) {
            $this->addFlash('error', 'Escribe un nombre para el torneo (máximo 255 caracteres).');

            return $this->redirectToRoute('app_admin_king_index');
        }

        $tournament = (new KingTournament())
            ->setName($name)
            ->setPlayedOn($this->parseDate((string) $request->request->get('played_on')));
        $this->em->persist($tournament);
        $this->em->flush();

        $this->addFlash('success', 'Torneo creado. Añade ahora las parejas.');

        return $this->backToTournament($tournament, 'pairs');
    }

    #[Route('/torneos/{id}', name: 'app_admin_king_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(KingTournament $tournament, Request $request): Response
    {
        $semifinals = $tournament->getMatchesByPhase(KingMatch::PHASE_SEMIFINAL);
        $final = $tournament->findMatch(KingMatch::PHASE_FINAL, 1);
        $third = $tournament->findMatch(KingMatch::PHASE_THIRD_PLACE, 1);

        $tab = (string) $request->query->get('tab', '');
        if (!in_array($tab, ['pairs', 'groups', 'final'], true)) {
            $tab = match (true) {
                $tournament->isFinished(), $semifinals !== [] => 'final',
                $tournament->hasGroupMatches() => 'groups',
                default => 'pairs',
            };
        }

        $groupMatches = [];
        $standings = [];
        $groupMatchesDone = 0;
        foreach (KingTournament::GROUPS as $group) {
            $groupMatches[$group] = $tournament->getGroupMatchesByTime($group);
            $standings[$group] = $this->standings->forGroup($tournament, $group);
            $groupMatchesDone += count(array_filter($groupMatches[$group], static fn (KingMatch $m): bool => $m->isFinished()));
        }

        $availablePlayers = array_values(array_filter(
            $this->players->findAllByName(),
            static fn ($player): bool => !$tournament->hasPlayer($player),
        ));

        return $this->render('admin/king/tournament.html.twig', [
            'tournament' => $tournament,
            'tab' => $tab,
            'availablePlayers' => $availablePlayers,
            'groupMatches' => $groupMatches,
            'groupMatchesDone' => $groupMatchesDone,
            'groupMatchesTotal' => array_sum(array_map('count', $groupMatches)),
            'maxPairs' => KingTournament::MAX_PAIRS,
            'minPerGroup' => KingTournament::MIN_PAIRS_PER_GROUP,
            'standings' => $standings,
            'semifinals' => $semifinals,
            'final' => $final,
            'third' => $third,
            'canFinalize' => !$tournament->isFinished() && $final?->isFinished() && $third?->isFinished(),
            'courts' => KingFlow::COURTS,
            'maxGames' => KingFlow::MAX_GAMES,
            'maxSets' => KingFlow::MAX_SETS,
            'points' => KingFlow::POINTS,
        ]);
    }

    #[Route('/torneos/{id}/editar', name: 'app_admin_king_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function edit(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        $name = trim((string) $request->request->get('name'));
        if ($name === '' || mb_strlen($name) > 255) {
            $this->addFlash('error', 'El nombre no puede estar vacío (máximo 255 caracteres).');

            return $this->backToTournament($tournament);
        }

        $tournament->setName($name)->setPlayedOn($this->parseDate((string) $request->request->get('played_on')));
        $this->em->flush();
        $this->addFlash('success', 'Torneo actualizado.');

        return $this->backToTournament($tournament);
    }

    #[Route('/torneos/{id}/eliminar', name: 'app_admin_king_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        if ($tournament->isFinished()) {
            $this->addFlash('error', 'Este torneo ya repartió puntos al ranking. Reábrelo antes de eliminarlo.');

            return $this->backToTournament($tournament);
        }

        $this->em->remove($tournament);
        $this->em->flush();
        $this->addFlash('success', 'Torneo eliminado.');

        return $this->redirectToRoute('app_admin_king_index');
    }

    // ---- Parejas -------------------------------------------------------

    #[Route('/torneos/{id}/parejas', name: 'app_admin_king_pair_add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addPair(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        $player1 = $this->players->find((int) $request->request->get('player1'));
        $player2 = $this->players->find((int) $request->request->get('player2'));
        if ($player1 === null || $player2 === null) {
            $this->addFlash('error', 'Elige el jugador 1 y el jugador 2.');

            return $this->backToTournament($tournament, 'pairs');
        }

        $this->attempt(fn () => $this->flow->addPair($tournament, $player1, $player2), 'Pareja añadida.');

        return $this->backToTournament($tournament, 'pairs');
    }

    #[Route('/torneos/{id}/parejas/{pairId}/quitar', name: 'app_admin_king_pair_remove', methods: ['POST'], requirements: ['id' => '\d+', 'pairId' => '\d+'])]
    public function removePair(KingTournament $tournament, #[MapEntity(id: 'pairId')] KingPair $pair, Request $request): Response
    {
        $this->assertCsrf($request);
        $this->assertPairBelongs($tournament, $pair);

        $this->attempt(fn () => $this->flow->removePair($tournament, $pair), 'Pareja eliminada.');

        return $this->backToTournament($tournament, 'pairs');
    }

    #[Route('/torneos/{id}/parejas/{pairId}/grupo', name: 'app_admin_king_pair_group', methods: ['POST'], requirements: ['id' => '\d+', 'pairId' => '\d+'])]
    public function setGroup(KingTournament $tournament, #[MapEntity(id: 'pairId')] KingPair $pair, Request $request): Response
    {
        $this->assertCsrf($request);
        $this->assertPairBelongs($tournament, $pair);

        $group = (string) $request->request->get('group');
        $this->attempt(fn () => $this->flow->setGroup($tournament, $pair, $group === '' ? null : $group));

        return $this->backToTournament($tournament, 'pairs');
    }

    #[Route('/torneos/{id}/parejas/{pairId}/desempate', name: 'app_admin_king_pair_tiebreak', methods: ['POST'], requirements: ['id' => '\d+', 'pairId' => '\d+'])]
    public function tiebreak(KingTournament $tournament, #[MapEntity(id: 'pairId')] KingPair $pair, Request $request): Response
    {
        $this->assertCsrf($request);
        $this->assertPairBelongs($tournament, $pair);

        $this->attempt(fn () => $this->flow->winTiebreak($tournament, $pair), 'Desempate aplicado: '.$pair->getName().' pasa por delante.');

        return $this->backToTournament($tournament, 'groups');
    }

    // ---- Cuadro y cierre -----------------------------------------------

    #[Route('/torneos/{id}/generar-grupos', name: 'app_admin_king_generate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function generate(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        $ok = $this->attempt(fn () => $this->flow->generateGroupMatches($tournament), 'Partidos de grupo generados. Ajusta horas y pistas si hace falta.');

        return $this->backToTournament($tournament, $ok ? 'groups' : 'pairs');
    }

    #[Route('/torneos/{id}/reiniciar-partidos', name: 'app_admin_king_reset', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reset(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        $ok = $this->attempt(fn () => $this->flow->resetMatches($tournament), 'Cuadro reiniciado. Ya puedes cambiar parejas y grupos.');

        return $this->backToTournament($tournament, $ok ? 'pairs' : 'groups');
    }

    #[Route('/torneos/{id}/finalizar', name: 'app_admin_king_finalize', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function finalize(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        $this->attempt(fn () => $this->flow->finalizeTournament($tournament), 'Torneo finalizado: los puntos ya cuentan para el ranking general.');

        return $this->backToTournament($tournament, 'final');
    }

    #[Route('/torneos/{id}/reabrir', name: 'app_admin_king_reopen', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reopen(KingTournament $tournament, Request $request): Response
    {
        $this->assertCsrf($request);

        $this->attempt(fn () => $this->flow->reopenTournament($tournament), 'Torneo reabierto: sus puntos se han retirado del ranking hasta que lo finalices otra vez.');

        return $this->backToTournament($tournament, 'final');
    }

    private function assertPairBelongs(KingTournament $tournament, KingPair $pair): void
    {
        if ($pair->getTournament() !== $tournament) {
            throw $this->createNotFoundException();
        }
    }
}
