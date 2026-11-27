<?php

namespace App\Entity;

use App\Repository\KingPlayerRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Jugador que participa en Rey de Reyes (el "pool" general del apartado).
 * Cada uno apunta a un User de la base de datos.
 */
#[ORM\Entity(repositoryClass: KingPlayerRepository::class)]
#[ORM\Table(name: 'king_player')]
class KingPlayer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getName(): string
    {
        $name = $this->user?->getName();

        return ($name !== null && trim($name) !== '') ? $name : 'Jugador '.$this->id;
    }
}
