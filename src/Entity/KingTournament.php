<?php

namespace App\Entity;

use App\Repository\KingTournamentRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un torneo de Rey de Reyes (normalmente un sábado): 2 grupos con el mismo número de parejas
 * (de 3 a 8 por grupo), liguilla a una vuelta en cada grupo, semifinales, final y partido por el 3º y 4º puesto.
 */
#[ORM\Entity(repositoryClass: KingTournamentRepository::class)]
#[ORM\Table(name: 'king_tournament')]
class KingTournament
{
    public const GROUPS = ['A', 'B'];
    public const MIN_PAIRS_PER_GROUP = 3;
    public const MAX_PAIRS_PER_GROUP = 8;
    public const MAX_PAIRS = 16;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $playedOn = null;

    /** Se rellena al pulsar "Finalizar torneo", cuando se reparten los puntos. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, KingPair> */
    #[ORM\OneToMany(targetEntity: KingPair::class, mappedBy: 'tournament', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $pairs;

    /** @var Collection<int, KingMatch> */
    #[ORM\OneToMany(targetEntity: KingMatch::class, mappedBy: 'tournament', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $matches;

    /** @var Collection<int, KingResult> */
    #[ORM\OneToMany(targetEntity: KingResult::class, mappedBy: 'tournament', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['points' => 'DESC', 'id' => 'ASC'])]
    private Collection $results;

    public function __construct()
    {
        $this->pairs = new ArrayCollection();
        $this->matches = new ArrayCollection();
        $this->results = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getPlayedOn(): ?\DateTimeImmutable
    {
        return $this->playedOn;
    }

    public function setPlayedOn(?\DateTimeImmutable $playedOn): static
    {
        $this->playedOn = $playedOn;

        return $this;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?\DateTimeImmutable $finishedAt): static
    {
        $this->finishedAt = $finishedAt;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isFinished(): bool
    {
        return $this->finishedAt !== null;
    }

    /** 'finished' (puntos repartidos), 'live' (partidos generados) o 'setup' (preparando parejas). */
    public function getStatus(): string
    {
        if ($this->isFinished()) {
            return 'finished';
        }

        return $this->matches->isEmpty() ? 'setup' : 'live';
    }

    // ---- Parejas -------------------------------------------------------

    /** @return Collection<int, KingPair> */
    public function getPairs(): Collection
    {
        return $this->pairs;
    }

    public function addPair(KingPair $pair): static
    {
        if (!$this->pairs->contains($pair)) {
            $this->pairs->add($pair);
            $pair->setTournament($this);
        }

        return $this;
    }

    public function removePair(KingPair $pair): static
    {
        $this->pairs->removeElement($pair);

        return $this;
    }

    /** @return list<KingPair> */
    public function getPairsInGroup(string $group): array
    {
        $pairs = array_filter(
            $this->pairs->toArray(),
            static fn (KingPair $p): bool => $p->getGroupName() === $group,
        );
        usort($pairs, static fn (KingPair $a, KingPair $b): int => $a->getId() <=> $b->getId());

        return array_values($pairs);
    }

    /** @return list<KingPair> */
    public function getUngroupedPairs(): array
    {
        return array_values(array_filter(
            $this->pairs->toArray(),
            static fn (KingPair $p): bool => $p->getGroupName() === null,
        ));
    }

    public function hasPlayer(KingPlayer $player): bool
    {
        foreach ($this->pairs as $pair) {
            if ($pair->hasPlayer($player)) {
                return true;
            }
        }

        return false;
    }

    // ---- Partidos ------------------------------------------------------

    /** @return Collection<int, KingMatch> */
    public function getMatches(): Collection
    {
        return $this->matches;
    }

    public function addMatch(KingMatch $match): static
    {
        if (!$this->matches->contains($match)) {
            $this->matches->add($match);
            $match->setTournament($this);
        }

        return $this;
    }

    public function removeMatch(KingMatch $match): static
    {
        $this->matches->removeElement($match);

        return $this;
    }

    /**
     * Partidos de una fase (y opcionalmente de un grupo), ordenados por slot.
     *
     * @return list<KingMatch>
     */
    public function getMatchesByPhase(string $phase, ?string $group = null): array
    {
        $matches = array_filter(
            $this->matches->toArray(),
            static fn (KingMatch $m): bool => $m->getPhase() === $phase
                && ($group === null || $m->getGroupName() === $group),
        );
        usort($matches, static fn (KingMatch $a, KingMatch $b): int => [$a->getGroupName(), $a->getSlot()] <=> [$b->getGroupName(), $b->getSlot()]);

        return array_values($matches);
    }

    /**
     * Partidos de un grupo ordenados por hora (los que no tienen hora, al final por slot).
     *
     * @return list<KingMatch>
     */
    public function getGroupMatchesByTime(string $group): array
    {
        $matches = $this->getMatchesByPhase(KingMatch::PHASE_GROUP, $group);
        usort($matches, static fn (KingMatch $a, KingMatch $b): int => [
            $a->getStartTime() === null ? 1 : 0,
            $a->getStartTime()?->format('H:i:s') ?? '',
            $a->getSlot(),
        ] <=> [
            $b->getStartTime() === null ? 1 : 0,
            $b->getStartTime()?->format('H:i:s') ?? '',
            $b->getSlot(),
        ]);

        return $matches;
    }

    public function findMatch(string $phase, int $slot): ?KingMatch
    {
        foreach ($this->matches as $match) {
            if ($match->getPhase() === $phase && $match->getSlot() === $slot && $match->getGroupName() === null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Parejas por grupo si los dos grupos tienen las mismas (y son suficientes); null si no.
     */
    public function getBalancedGroupSize(): ?int
    {
        $sizes = array_map(fn (string $g): int => count($this->getPairsInGroup($g)), self::GROUPS);
        if (count(array_unique($sizes)) !== 1 || $sizes[0] < self::MIN_PAIRS_PER_GROUP) {
            return null;
        }

        return $sizes[0];
    }

    /** Partidos de grupo que tendrá cada grupo con $size parejas (liguilla a una vuelta). */
    public static function groupMatchCount(int $size): int
    {
        return intdiv($size * ($size - 1), 2);
    }

    /** Rondas de una liguilla de $size parejas (con número impar, una descansa en cada ronda). */
    public static function roundCount(int $size): int
    {
        return $size % 2 === 0 ? $size - 1 : $size;
    }

    /** Número de ronda (1..n) de un partido de grupo, según su slot. */
    public function getRoundOf(KingMatch $match): int
    {
        $size = count($this->getPairsInGroup((string) $match->getGroupName()));
        $perRound = max(1, intdiv($size, 2));

        return intdiv($match->getSlot() - 1, $perRound) + 1;
    }

    public function hasGroupMatches(): bool
    {
        return $this->getMatchesByPhase(KingMatch::PHASE_GROUP) !== [];
    }

    // ---- Resultados ----------------------------------------------------

    /** @return Collection<int, KingResult> */
    public function getResults(): Collection
    {
        return $this->results;
    }

    public function addResult(KingResult $result): static
    {
        if (!$this->results->contains($result)) {
            $this->results->add($result);
            $result->setTournament($this);
        }

        return $this;
    }

    public function clearResults(): static
    {
        $this->results->clear();

        return $this;
    }
}
