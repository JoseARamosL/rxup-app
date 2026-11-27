<?php

namespace App\Controller;

use App\Entity\KingMatch;
use App\Entity\KingTournament;
use App\Repository\KingTournamentRepository;
use App\Service\KingOfKings\KingRanking;
use App\Service\KingOfKings\KingStandings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Rey de Reyes (público): clasificación, partidos en directo y ranking general para los jugadores.
 * No expone datos de contacto: solo nombres, parejas y resultados.
 */
#[Route('/rey-de-reyes')]
class KingPublicController extends AbstractController
{
    public function __construct(
        private readonly KingTournamentRepository $tournaments,
        private readonly KingStandings $standings,
        private readonly KingRanking $ranking,
    ) {
    }

    #[Route('', name: 'app_king_index', methods: ['GET'])]
    public function index(): Response
    {
        $current = $this->tournaments->findCurrent();

        return $this->render('king/index.html.twig', [
            'tournament' => $current,
            'live' => $current !== null ? $this->liveData($current) : [],
            'ranking' => $this->ranking->build(),
            'tournaments' => $this->tournaments->findAllRecentFirst(),
        ]);
    }

    #[Route('/ranking', name: 'app_king_ranking', methods: ['GET'])]
    public function ranking(): Response
    {
        return $this->render('king/ranking.html.twig', [
            'ranking' => $this->ranking->build(),
        ]);
    }

    #[Route('/torneos/{id}', name: 'app_king_tournament', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function tournament(KingTournament $tournament): Response
    {
        return $this->render('king/tournament.html.twig', [
            'tournament' => $tournament,
            'live' => $this->liveData($tournament),
        ]);
    }

    /** Fragmento HTML que la página recarga cada pocos segundos para seguir el torneo en directo. */
    #[Route('/torneos/{id}/directo', name: 'app_king_live', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function live(KingTournament $tournament): Response
    {
        $response = $this->render('king/_live.html.twig', ['tournament' => $tournament] + $this->liveData($tournament));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** @return array<string, mixed> */
    private function liveData(KingTournament $tournament): array
    {
        $groupMatches = [];
        $standings = [];
        foreach (KingTournament::GROUPS as $group) {
            $groupMatches[$group] = $tournament->getMatchesByPhase(KingMatch::PHASE_GROUP, $group);
            $standings[$group] = $this->standings->forGroup($tournament, $group);
        }

        $liveMatches = array_values(array_filter(
            $tournament->getMatches()->toArray(),
            static fn (KingMatch $m): bool => $m->isLive(),
        ));

        return [
            'groupMatches' => $groupMatches,
            'standings' => $standings,
            'semifinals' => $tournament->getMatchesByPhase(KingMatch::PHASE_SEMIFINAL),
            'final' => $tournament->findMatch(KingMatch::PHASE_FINAL, 1),
            'third' => $tournament->findMatch(KingMatch::PHASE_THIRD_PLACE, 1),
            'liveMatches' => $liveMatches,
        ];
    }
}
