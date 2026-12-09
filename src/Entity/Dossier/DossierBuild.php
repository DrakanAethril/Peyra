<?php

declare(strict_types=1);

namespace App\Entity\Dossier;

use App\Entity\Identity\User;
use App\Enum\Dossier\DossierBuildState;
use App\Repository\Dossier\DossierBuildRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A construction « Avec Claude » (conception § 17.5.1, lot 10 step 10.6): a teacher's template made of the chunks of
 * `peyra-dossier/1` the connector sends, one after the other. Its author, the template it makes - which carries its
 * state until it is published -, the format's version, its state, its last plausibility report and its last check.
 * Global, like a FEC import: a teacher's gesture on the library, never a dossier's content; DossierBuildVoter gives it to
 * its author alone. DossierBuilds is its only door.
 */
#[ORM\Entity(repositoryClass: DossierBuildRepository::class)]
#[ORM\Table(name: 'dossier_build')]
#[ORM\Index(name: 'idx_dossier_build_state', columns: ['state'])]
class DossierBuild
{
    /** The refusals a construction keeps, the most recent. */
    public const int REFUSALS_KEPT = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $author;

    /** The template it makes; the construction goes with it when it is deleted. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Dossier $template;

    /** The `peyra-dossier/N` its chunks are written in. */
    #[ORM\Column]
    private int $formatVersion;

    #[ORM\Column(length: 16, enumType: DossierBuildState::class)]
    private DossierBuildState $state = DossierBuildState::Building;

    /** The plausibility report of its installed chunks (PlausibilityReport::toArray()), read again after each one. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $lastReport = null;

    /** The automatic check's last result (step 10.10). */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $lastCheck = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * The copy a prolonged construction starts from (BuildBase::toArray()), read once at its creation (step 10.10b);
     * null for a construction started from a chunk `societe`.
     *
     * @var ?array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $base = null;

    /**
     * The chunks `dossier_add` refused, oldest first (conception § 17.4.3): when, the chunk, the path, the code, the
     * connection - never the document nor its values. What shows which part of the catalogue the model reads badly.
     *
     * @var ?list<array{at: string, chunk: string, path: string, code: string, connection: ?int}>
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $refusals = null;

    /** @param ?array<string, mixed> $base */
    public function __construct(User $author, Dossier $template, int $formatVersion, \DateTimeImmutable $createdAt, ?array $base = null)
    {
        if (!$template->isTemplate() || $template->getOwner() !== $author || !$author->isTeacher()) {
            throw new \LogicException('A construction makes a template of its teacher’s own.');
        }
        $this->author = $author;
        $this->template = $template;
        $this->formatVersion = $formatVersion;
        $this->createdAt = $createdAt;
        $this->base = $base;
        $template->enterBuild(DossierBuildState::Building);
    }

    /** @return ?array<string, mixed> */
    public function getBase(): ?array
    {
        return $this->base;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getTemplate(): Dossier
    {
        return $this->template;
    }

    public function getFormatVersion(): int
    {
        return $this->formatVersion;
    }

    public function getState(): DossierBuildState
    {
        return $this->state;
    }

    /** @return array<array-key, mixed>|null */
    public function getLastReport(): ?array
    {
        return $this->lastReport;
    }

    /** @param array<array-key, mixed> $report */
    public function report(array $report): void
    {
        $this->lastReport = $report;
    }

    /** @return array<array-key, mixed>|null */
    public function getLastCheck(): ?array
    {
        return $this->lastCheck;
    }

    /** « Terminer et contrôler », or « Relancer le contrôle »: the check runs; the template is read only meanwhile. */
    public function startChecking(): void
    {
        if (!\in_array($this->state, [DossierBuildState::Building, DossierBuildState::ToCorrect, DossierBuildState::ToReview], true)) {
            throw new \LogicException('A construction is checked while built, or to correct, or to review.');
        }
        $this->move(DossierBuildState::Checking);
    }

    /**
     * The check's result kept: « À relire » when green, « À corriger » otherwise.
     *
     * @param array<array-key, mixed> $check
     */
    public function checked(array $check, bool $green): void
    {
        if (DossierBuildState::Checking !== $this->state) {
            throw new \LogicException('A check ends a construction being checked.');
        }
        $this->lastCheck = $check;
        $this->move($green ? DossierBuildState::ToReview : DossierBuildState::ToCorrect);
    }

    /** Published: its template becomes an ordinary one (distributable, shareable, duplicable). */
    public function publish(): void
    {
        if (DossierBuildState::ToReview !== $this->state) {
            throw new \LogicException('A construction is published once its check is green.');
        }
        $this->move(DossierBuildState::Published);
    }

    private function move(DossierBuildState $state): void
    {
        $this->state = $state;
        $this->template->enterBuild($state);
    }

    /**
     * A refusal of `dossier_add` noted (the view `refusals` of `dossier_get`): it writes nothing else and takes no place
     * among the construction's chunks. The last REFUSALS_KEPT are kept.
     */
    public function noteRefusal(string $chunk, string $path, string $code, ?int $connectionId, \DateTimeImmutable $at): void
    {
        $refusals = [...$this->getRefusals(), ['at' => $at->format('Y-m-d H:i:s'), 'chunk' => $chunk, 'path' => $path, 'code' => $code, 'connection' => $connectionId]];
        $this->refusals = \array_slice($refusals, -self::REFUSALS_KEPT);
    }

    /** @return list<array{at: string, chunk: string, path: string, code: string, connection: ?int}> */
    public function getRefusals(): array
    {
        return $this->refusals ?? [];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
