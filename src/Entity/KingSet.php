<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'king_set')]
class KingSet
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'sets')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?KingMatch $match = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $number = 1;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $games1 = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $games2 = 0;

    public function __construct(int $number = 1, int $games1 = 0, int $games2 = 0)
    {
        $this->number = $number;
        $this->games1 = $games1;
        $this->games2 = $games2;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMatch(): ?KingMatch
    {
        return $this->match;
    }

    public function setMatch(?KingMatch $match): static
    {
        $this->match = $match;

        return $this;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function setNumber(int $number): static
    {
        $this->number = $number;

        return $this;
    }

    public function getGames1(): int
    {
        return $this->games1;
    }

    public function setGames1(int $games1): static
    {
        $this->games1 = $games1;

        return $this;
    }

    public function getGames2(): int
    {
        return $this->games2;
    }

    public function setGames2(int $games2): static
    {
        $this->games2 = $games2;

        return $this;
    }

    /** 1 si gana la pareja 1, 2 si gana la pareja 2, 0 si hay empate. */
    public function getWinnerSide(): int
    {
        if ($this->games1 === $this->games2) {
            return 0;
        }

        return $this->games1 > $this->games2 ? 1 : 2;
    }
}
