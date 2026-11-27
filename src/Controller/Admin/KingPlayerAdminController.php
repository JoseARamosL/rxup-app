<?php

namespace App\Controller\Admin;

use App\Entity\KingPlayer;
use App\Entity\User;
use App\Repository\KingPlayerRepository;
use App\Repository\UserRepository;
use App\Service\KingOfKings\KingRanking;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Rey de Reyes (panel admin): jugadores del apartado y ranking general.
 */
#[Route('/admin/rey-de-reyes')]
#[IsGranted('ROLE_ADMIN')]
class KingPlayerAdminController extends AbstractKingAdminController
{
    public function __construct(
        private readonly KingPlayerRepository $players,
        private readonly UserRepository $users,
        private readonly KingRanking $ranking,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/jugadores', name: 'app_admin_king_players', methods: ['GET'])]
    public function index(): Response
    {
        $kingPlayers = $this->players->findAllByName();

        $inUse = [];
        foreach ($kingPlayers as $player) {
            $inUse[$player->getId()] = $this->players->isInUse($player);
        }

        return $this->render('admin/king/players.html.twig', [
            'kingPlayers' => $kingPlayers,
            'inUse' => $inUse,
            'availableUsers' => $this->players->findAvailableUsers(),
        ]);
    }

    /** Añade a Rey de Reyes un jugador que ya existe en la base de datos. */
    #[Route('/jugadores/anadir/{id}', name: 'app_admin_king_player_add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addExisting(User $user, Request $request): Response
    {
        $this->assertCsrf($request);

        if ($this->players->findOneByUser($user) === null) {
            $this->em->persist((new KingPlayer())->setUser($user));
            $this->em->flush();
            $this->addFlash('success', ($user->getName() ?: 'Jugador').' añadido a Rey de Reyes.');
        }

        return $this->redirectToRoute('app_admin_king_players');
    }

    /** Crea un jugador nuevo (como en "Jugadores") y lo añade a Rey de Reyes. */
    #[Route('/jugadores/nuevo', name: 'app_admin_king_player_create', methods: ['POST'])]
    public function createNew(Request $request, UserPasswordHasherInterface $passwordHasher): Response
    {
        $this->assertCsrf($request);

        $name = trim((string) $request->request->get('name'));
        $email = trim((string) $request->request->get('email')) ?: null;
        $phone = trim((string) $request->request->get('phone')) ?: null;

        if ($name === '' || mb_strlen($name) > 255) {
            $this->addFlash('error', 'El nombre del jugador es obligatorio.');

            return $this->redirectToRoute('app_admin_king_players');
        }
        if ($email !== null && (mb_strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            $this->addFlash('error', 'El correo electrónico no es válido.');

            return $this->redirectToRoute('app_admin_king_players');
        }
        if ($phone !== null && mb_strlen($phone) > 20) {
            $this->addFlash('error', 'El teléfono es demasiado largo (máximo 20 caracteres).');

            return $this->redirectToRoute('app_admin_king_players');
        }

        foreach (['email' => $email, 'phone' => $phone] as $field => $value) {
            if ($value !== null && $this->users->findOneBy([$field => $value]) !== null) {
                $this->addFlash('error', 'Ya existe un jugador con ese '.($field === 'email' ? 'correo' : 'teléfono').': búscalo en la lista de jugadores existentes y añádelo desde ahí.');

                return $this->redirectToRoute('app_admin_king_players');
            }
        }

        // Igual que al crear jugadores desde la sección "Jugadores"
        $user = (new User())->setName($name)->setEmail($email)->setPhone($phone)->setRoles(['ROLE_USER']);
        $user->setPassword($passwordHasher->hashPassword($user, 'nopassword'));
        $this->em->persist($user);
        $this->em->persist((new KingPlayer())->setUser($user));
        $this->em->flush();

        $this->addFlash('success', $name.' creado y añadido a Rey de Reyes.');

        return $this->redirectToRoute('app_admin_king_players');
    }

    #[Route('/jugadores/{id}/quitar', name: 'app_admin_king_player_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function remove(KingPlayer $player, Request $request): Response
    {
        $this->assertCsrf($request);

        if ($this->players->isInUse($player)) {
            $this->addFlash('error', $player->getName().' ya está en una pareja o tiene puntos: no se puede quitar de Rey de Reyes.');

            return $this->redirectToRoute('app_admin_king_players');
        }

        $name = $player->getName();
        $this->em->remove($player);
        $this->em->flush();
        $this->addFlash('success', $name.' quitado de Rey de Reyes (sigue existiendo como jugador).');

        return $this->redirectToRoute('app_admin_king_players');
    }

    #[Route('/ranking', name: 'app_admin_king_ranking', methods: ['GET'])]
    public function ranking(): Response
    {
        return $this->render('admin/king/ranking.html.twig', [
            'ranking' => $this->ranking->build(),
        ]);
    }
}
