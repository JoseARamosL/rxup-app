<?php

namespace App\Entity;

use App\Repository\KingResultRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Puntos que un jugador se lleva de un torneo. Se crean al finalizar el torneo;
 * el ranking general es la suma de estos puntos por jugador.
 */
#[ORM\Entity(repositoryClass: KingResultRepository::class)]
#[ORM\Table(name: 'king_result')]
#[ORM\UniqueConstraint(name: 'uniq_king_result_tournament_player', columns: ['tournament_id', 'player_id'])]
class KingResult
{
    public const PLACEMENT_FIRST = '1';
    public const PLACEMENT_SECOND = '2';
    public const PLACEMENT_THIRD = '3';
    public const PLACEMENT_FOURTH = '4';
    public const PLACEMENT_GROUP_THIRD = 'G3';
    public const PLACEMENT_GROUP_FOURTH = 'G4';

    /** Placement de quien queda en la posición $position (3 o más) de su grupo: 'G3', 'G4', 'G5'... */
    public static function groupPlacement(int $position): string
    {
        return 'G'.$position;
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'results')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?KingTournament $tournament = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?KingPlayer $player = null;

    #[ORM\Column(length: 2)]
    private string $placement = self::PLACEMENT_GROUP_FOURTH;

    #[ORM\Column]
    private int $points = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTournament(): ?KingTournament
    {
        return $this->tournament;
    }

    public function setTournament(?KingTournament $tournament): static
    {
        $this->tournament = $tournament;

        return $this;
    }

    public function getPlayer(): ?KingPlayer
    {
        return $this->player;
    }

    public function setPlayer(?KingPlayer $player): static
    {
        $this->player = $player;

        return $this;
    }

    public function getPlacement(): string
    {
        return $this->placement;
    }

    public function setPlacement(string $placement): static
    {
        $this->placement = $placement;

        return $this;
    }

    public function getPoints(): int
    {
        return $this->points;
    }

    public function setPoints(int $points): static
    {
        $this->points = $points;

        return $this;
    }

    public function getPlacementLabel(): string
    {
        return match ($this->placement) {
            self::PLACEMENT_FIRST => '1º puesto',
            self::PLACEMENT_SECOND => '2º puesto',
            self::PLACEMENT_THIRD => '3º puesto',
            self::PLACEMENT_FOURTH => '4º puesto',
            self::PLACEMENT_GROUP_THIRD => '3º de grupo',
            self::PLACEMENT_GROUP_FOURTH => '4º de grupo',
            default => str_starts_with($this->placement, 'G') ? substr($this->placement, 1).'º de grupo' : $this->placement,
        };
    }
}
