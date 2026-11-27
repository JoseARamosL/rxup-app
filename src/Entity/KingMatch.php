<?php

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'king_match')]
class KingMatch
{
    public const PHASE_GROUP = 'group';
    public const PHASE_SEMIFINAL = 'semifinal';
    public const PHASE_FINAL = 'final';
    public const PHASE_THIRD_PLACE = 'third_place';

    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_LIVE = 'live';
    public const STATUS_FINISHED = 'finished';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'matches')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?KingTournament $tournament = null;

    #[ORM\Column(length: 20)]
    private string $phase = self::PHASE_GROUP;

    /** 'A' o 'B' en la fase de grupos; null en la fase final. */
    #[ORM\Column(length: 1, nullable: true)]
    private ?string $groupName = null;

    /** Orden dentro de su fase/grupo (1..6 en grupos, 1..2 en semifinales, 1 en final). */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $slot = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?KingPair $pair1 = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?KingPair $pair2 = null;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $court = null;

    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startTime = null;

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_SCHEDULED;

    /** @var Collection<int, KingSet> */
    #[ORM\OneToMany(targetEntity: KingSet::class, mappedBy: 'match', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['number' => 'ASC'])]
    private Collection $sets;

    public function __construct()
    {
        $this->sets = new ArrayCollection();
    }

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

    public function getPhase(): string
    {
        return $this->phase;
    }

    public function setPhase(string $phase): static
    {
        $this->phase = $phase;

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

    public function getSlot(): int
    {
        return $this->slot;
    }

    public function setSlot(int $slot): static
    {
        $this->slot = $slot;

        return $this;
    }

    public function getPair1(): ?KingPair
    {
        return $this->pair1;
    }

    public function setPair1(?KingPair $pair1): static
    {
        $this->pair1 = $pair1;

        return $this;
    }

    public function getPair2(): ?KingPair
    {
        return $this->pair2;
    }

    public function setPair2(?KingPair $pair2): static
    {
        $this->pair2 = $pair2;

        return $this;
    }

    public function getCourt(): ?string
    {
        return $this->court;
    }

    public function setCourt(?string $court): static
    {
        $this->court = $court;

        return $this;
    }

    public function getStartTime(): ?\DateTimeImmutable
    {
        return $this->startTime;
    }

    public function setStartTime(?\DateTimeImmutable $startTime): static
    {
        $this->startTime = $startTime;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function isFinished(): bool
    {
        return $this->status === self::STATUS_FINISHED;
    }

    public function isLive(): bool
    {
        return $this->status === self::STATUS_LIVE;
    }

    /** ¿Tiene algún set apuntado o está terminado? (no se puede borrar sin perder datos) */
    public function isStarted(): bool
    {
        return $this->isFinished() || !$this->sets->isEmpty();
    }

    /** @return Collection<int, KingSet> */
    public function getSets(): Collection
    {
        return $this->sets;
    }

    public function addSet(KingSet $set): static
    {
        if (!$this->sets->contains($set)) {
            $this->sets->add($set);
            $set->setMatch($this);
        }

        return $this;
    }

    public function clearSets(): static
    {
        // orphanRemoval se encarga de borrarlos en el flush
        $this->sets->clear();

        return $this;
    }

    /** Sets ganados por el lado 1 o 2. */
    public function getSetsWon(int $side): int
    {
        $won = 0;
        foreach ($this->sets as $set) {
            if ($set->getWinnerSide() === $side) {
                ++$won;
            }
        }

        return $won;
    }

    /** Juegos totales a favor del lado 1 o 2 (suma de todos los sets). */
    public function getGames(int $side): int
    {
        $total = 0;
        foreach ($this->sets as $set) {
            $total += $side === 1 ? $set->getGames1() : $set->getGames2();
        }

        return $total;
    }

    /** 1 o 2 según quién gana más sets; 0 si no hay ganador todavía (sin sets o empatados). */
    public function getWinnerSide(): int
    {
        $s1 = $this->getSetsWon(1);
        $s2 = $this->getSetsWon(2);

        if ($s1 === $s2) {
            return 0;
        }

        return $s1 > $s2 ? 1 : 2;
    }

    public function getWinner(): ?KingPair
    {
        return match ($this->getWinnerSide()) {
            1 => $this->pair1,
            2 => $this->pair2,
            default => null,
        };
    }

    public function getLoser(): ?KingPair
    {
        return match ($this->getWinnerSide()) {
            1 => $this->pair2,
            2 => $this->pair1,
            default => null,
        };
    }

    /** Marcador en texto: "6-4 / 3-6 / 7-5". */
    public function getScoreText(): string
    {
        $parts = [];
        foreach ($this->sets as $set) {
            $parts[] = $set->getGames1().'-'.$set->getGames2();
        }

        return implode(' / ', $parts);
    }

    public function getPhaseLabel(): string
    {
        return match ($this->phase) {
            self::PHASE_GROUP => 'Grupo '.$this->groupName,
            self::PHASE_SEMIFINAL => 'Semifinal '.$this->slot,
            self::PHASE_FINAL => 'Final',
            self::PHASE_THIRD_PLACE => '3º y 4º puesto',
            default => $this->phase,
        };
    }
}
