<?php

namespace App\Controller\Admin;

use App\Entity\KingMatch;
use App\Service\KingOfKings\KingFlow;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Rey de Reyes (panel admin): hora, pista y marcador de cada partido, pensado para apuntarlo en directo desde el móvil.
 */
#[Route('/admin/rey-de-reyes/partidos')]
#[IsGranted('ROLE_ADMIN')]
class KingMatchAdminController extends AbstractKingAdminController
{
    public function __construct(private readonly KingFlow $flow)
    {
    }

    #[Route('/{id}/guardar', name: 'app_admin_king_match_save', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function save(KingMatch $match, Request $request): Response
    {
        $this->assertCsrf($request);

        $tournament = $match->getTournament();
        $finish = $request->request->get('do') === 'finish';
        $hadSemifinals = $tournament->getMatchesByPhase(KingMatch::PHASE_SEMIFINAL) !== [];

        $ok = $this->attempt(fn () => $this->flow->saveMatch(
            $match,
            $this->parseTime((string) $request->request->get('start_time')),
            (string) $request->request->get('court'),
            $request->request->all('sets'),
            $finish,
        ));

        $tab = $match->getPhase() === KingMatch::PHASE_GROUP ? 'groups' : 'final';

        if ($ok) {
            $createdSemifinals = !$hadSemifinals && $tournament->getMatchesByPhase(KingMatch::PHASE_SEMIFINAL) !== [];
            if ($createdSemifinals) {
                $this->addFlash('success', 'Partido finalizado. Fase de grupos completa: ya están las semifinales.');
                $tab = 'final';
            } else {
                $this->addFlash('success', $finish ? 'Partido finalizado.' : 'Marcador guardado.');
            }
        }

        return $this->backToTournament($tournament, $tab, $match->getId());
    }

    #[Route('/{id}/reabrir', name: 'app_admin_king_match_reopen', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reopen(KingMatch $match, Request $request): Response
    {
        $this->assertCsrf($request);

        $this->attempt(fn () => $this->flow->reopenMatch($match), 'Partido reabierto: corrige el marcador y vuelve a finalizarlo.');

        $tab = $match->getPhase() === KingMatch::PHASE_GROUP ? 'groups' : 'final';

        return $this->backToTournament($match->getTournament(), $tab, $match->getId());
    }
}
