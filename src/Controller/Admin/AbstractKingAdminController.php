<?php

namespace App\Controller\Admin;

use App\Entity\KingTournament;
use App\Service\KingOfKings\KingException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Utilidades comunes de los controladores del apartado Rey de Reyes (panel admin).
 */
#[IsGranted('ROLE_ADMIN')]
abstract class AbstractKingAdminController extends AbstractController
{
    protected function assertCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('king', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF no válido.');
        }
    }

    /**
     * Ejecuta una acción del torneo; si incumple una regla, muestra el motivo en rojo en lugar de romper.
     */
    protected function attempt(callable $action, ?string $success = null): bool
    {
        try {
            $action();
        } catch (KingException $e) {
            $this->addFlash('error', $e->getMessage());

            return false;
        }

        if ($success !== null) {
            $this->addFlash('success', $success);
        }

        return true;
    }

    protected function backToTournament(KingTournament $tournament, ?string $tab = null, ?int $matchId = null): RedirectResponse
    {
        $params = ['id' => $tournament->getId()];
        if ($tab !== null) {
            $params['tab'] = $tab;
        }

        $url = $this->generateUrl('app_admin_king_show', $params);

        return $this->redirect($matchId !== null ? $url.'#partido-'.$matchId : $url);
    }

    protected function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    protected function parseTime(string $value): ?\DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('!H:i', $value);

        return $time !== false && $time->format('H:i') === $value ? $time : null;
    }
}
