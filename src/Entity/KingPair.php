<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Pareja de un torneo concreto de Rey de Reyes. Las parejas cambian cada sábado.
 */
#[ORM\Entity]
#[ORM\Table(name: 'king_pair')]
class KingPair
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'pairs')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?KingTournament $tournament = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?KingPlayer $player1 = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?KingPlayer $player2 = null;

    /** 'A' o 'B'; null mientras no esté asignada a un grupo. */
    #[ORM\Column(length: 1, nullable: true)]
    private ?string $groupName = null;

    /** Desempate manual: a igualdad total gana la pareja con valor más alto. */
    #[ORM\Column(options: ['default' => 0])]
    private int $tiebreak = 0;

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

    public function getPlayer1(): ?KingPlayer
    {
        return $this->player1;
    }

    public function setPlayer1(?KingPlayer $player1): static
    {
        $this->player1 = $player1;

        return $this;
    }

    public function getPlayer2(): ?KingPlayer
    {
        return $this->player2;
    }

    public function setPlayer2(?KingPlayer $player2): static
    {
        $this->player2 = $player2;

        return $this;
    }

    public function getGroupName(): ?string
    {
        return $this->groupName;
    }

    public function setGroupName(?string $groupName): static
    {
        $this->groupName = $groupName;

        return $this;
    }

    public function getTiebreak(): int
    {
        return $this->tiebreak;
    }

    public function setTiebreak(int $tiebreak): static
    {
        $this->tiebreak = $tiebreak;

        return $this;
    }

    public function getName(): string
    {
        return $this->player1?->getName().' / '.$this->player2?->getName();
    }

    /** @return list<KingPlayer> */
    public function getPlayers(): array
    {
        return array_values(array_filter([$this->player1, $this->player2]));
    }

    public function hasPlayer(KingPlayer $player): bool
    {
        return $this->player1?->getId() === $player->getId()
            || $this->player2?->getId() === $player->getId();
    }
}
