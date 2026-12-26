<?php

declare(strict_types=1);

namespace App\Entity\Dossier;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A chunk a construction received (conception § 17.5.1): its rank, its nature and its period, the document as it came
 * (gzip then base64) and its SHA-256, when it came and through which connection, its state, the step point posed before
 * it was installed, the error of a failed installation, and the preview the validator computed when it accepted it
 * (BuildPreview::toArray()). Global like its construction. A document is never rewritten: a chunk rewound or failed keeps
 * it in the construction's history.
 */
#[ORM\Entity(repositoryClass: DossierBuildChunkRepository::class)]
#[ORM\Table(name: 'dossier_build_chunk')]
#[ORM\UniqueConstraint(name: 'uniq_dossier_build_chunk_rank', columns: ['build_id', 'chunk_rank'])]
class DossierBuildChunk
{
    /** Failed print passes in a row, and how long they lasted, before Peyra stops trying by itself (step 15.2). */
    public const int PRINT_TRIES = 10;

    public const string PRINT_PATIENCE = '+1 hour';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DossierBuild $build;

    /** 1 for the first chunk received, rewound and failed ones counted. */
    #[ORM\Column(name: 'chunk_rank')]
    private int $rank;

    #[ORM\Column(length: 16, enumType: BuildChunkKind::class)]
    private BuildChunkKind $kind;

    /** The period an `operations` or `paie` chunk covers; null for the others. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $periodFrom;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $periodTo;

    /** The JSON received, gzip then base64. */
    #[ORM\Column(type: Types::TEXT, length: 16777215)]
    private string $document;

    #[ORM\Column(length: 64)]
    private string $sha256;

    /** The preview the validator computed when it accepted the chunk. */
    #[ORM\Column(type: Types::JSON)]
    private array $preview;

    #[ORM\Column]
    private \DateTimeImmutable $receivedAt;

    /** The connector's connection that sent it (step 10.11); null when it came another way. */
    #[ORM\Column(nullable: true)]
    private ?int $connectionId;

    #[ORM\Column(length: 16, enumType: DossierBuildChunkState::class)]
    private DossierBuildChunkState $state = DossierBuildChunkState::Installing;

    /** The point posed before it was installed: where a failure, or a return before it, takes the template back. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?RestorePoint $stepPoint = null;

    /** When a pass began writing it: a pass found begun and unfinished died, and the next one starts from the point. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $installStartedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $installedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $failedAt = null;

    /** Why its installation failed, in a sentence. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $failure = null;

    /**
     * What its installation leaves for the chunks after it (step 10.7): the sales' numbers by `ref`, which a settlement
     * or a credit note of a later chunk names; how many pièces it prints; the months its installation assembled (10.8a);
     * the missions it created, by their key (10.9) - outside the template, so that a return before it deletes them.
     *
     * @var ?array{refs: array<string, string>, prints: int, assembled?: list<string>, missions?: array<string, int>}
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $installation = null;

    /** How many print passes in a row failed (Gotenberg away, a pièce it cannot render); null once none did (step 10.R2). */
    #[ORM\Column(nullable: true)]
    private ?int $printFailures = null;

    /**
     * Set while its pièces wait for the print pass (conception § 17.5.2, « l'impression attend »); while print passes fail,
     * the first of them. Null with failures counted: Peyra stopped trying (step 15.2), its author asks again.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $printRequestedAt = null;

    /** @param array<array-key, mixed> $preview */
    public function __construct(DossierBuild $build, int $rank, BuildChunkKind $kind, ?\DateTimeImmutable $periodFrom, ?\DateTimeImmutable $periodTo, string $json, array $preview, ?int $connectionId, \DateTimeImmutable $receivedAt)
    {
        $this->build = $build;
        $this->rank = $rank;
        $this->kind = $kind;
        $this->periodFrom = $periodFrom;
        $this->periodTo = $periodTo;
        $this->document = base64_encode((string) gzencode($json, 9));
        $this->sha256 = hash('sha256', $json);
        $this->preview = $preview;
        $this->connectionId = $connectionId;
        $this->receivedAt = $receivedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBuild(): DossierBuild
    {
        return $this->build;
    }

    public function getRank(): int
    {
        return $this->rank;
    }

    public function getKind(): BuildChunkKind
    {
        return $this->kind;
    }

    public function getPeriodFrom(): ?\DateTimeImmutable
    {
        return $this->periodFrom;
    }

    public function getPeriodTo(): ?\DateTimeImmutable
    {
        return $this->periodTo;
    }

    /** The JSON received, as it came. */
    public function getJson(): string
    {
        $bytes = base64_decode($this->document, true);
        $json = false === $bytes ? false : gzdecode($bytes);

        return false === $json ? throw new \LogicException('A chunk keeps its document readable.') : $json;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    /** @return array<array-key, mixed> */
    public function getPreview(): array
    {
        return $this->preview;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getConnectionId(): ?int
    {
        return $this->connectionId;
    }

    public function getState(): DossierBuildChunkState
    {
        return $this->state;
    }

    public function getStepPoint(): ?RestorePoint
    {
        return $this->stepPoint;
    }

    public function poseStepPoint(RestorePoint $point): void
    {
        $this->stepPoint = $point;
    }

    public function getInstallStartedAt(): ?\DateTimeImmutable
    {
        return $this->installStartedAt;
    }

    public function startInstalling(\DateTimeImmutable $at): void
    {
        $this->installStartedAt = $at;
    }

    /** The template went back to the point after a pass that died: the next one installs it from the start. */
    public function restartInstalling(): void
    {
        $this->installStartedAt = null;
    }

    public function getInstalledAt(): ?\DateTimeImmutable
    {
        return $this->installedAt;
    }

    public function markInstalled(\DateTimeImmutable $at): void
    {
        $this->state = DossierBuildChunkState::Installed;
        $this->installedAt = $at;
    }

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function markFailed(string $failure, \DateTimeImmutable $at): void
    {
        $this->state = DossierBuildChunkState::Failed;
        $this->failure = mb_substr($failure, 0, 500);
        $this->failedAt = $at;
    }

    public function getFailedAt(): ?\DateTimeImmutable
    {
        return $this->failedAt;
    }

    /** Its step point about to be deleted: the construction published (step 10.10). */
    public function forgetStepPoint(): void
    {
        $this->stepPoint = null;
    }

    /**
     * The template went back before this chunk, or before an earlier one (conception § 17.5.5): its document stays in the
     * construction's history, nothing of it is in the template any more, and its step point is gone.
     */
    public function markRewound(): void
    {
        $this->state = DossierBuildChunkState::Rewound;
        $this->printRequestedAt = null;
        $this->printFailures = null;
        $this->stepPoint = null;
    }

    /**
     * What the installation wrote that a later chunk names, and the pièces left to the print pass.
     *
     * @param array<string, string> $refs the sales' numbers by `ref`
     */
    public function recordInstallation(array $refs, int $prints, \DateTimeImmutable $at): void
    {
        $this->installation = ['refs' => $refs, 'prints' => $prints];
        $this->printRequestedAt = $prints > 0 ? $at : null;
    }

    /**
     * The months its installation assembled (« 2026-01 »): a month is assembled once, by the chunk that completed it.
     *
     * @param list<string> $months
     */
    public function recordAssembled(array $months): void
    {
        if ([] !== $months) {
            $this->installation = ['refs' => $this->installation['refs'] ?? [], 'prints' => $this->installation['prints'] ?? 0, 'assembled' => $months];
        }
    }

    /** @return list<string> */
    public function getAssembled(): array
    {
        return $this->installation['assembled'] ?? [];
    }

    /** A mission of the chunk created (step 10.9), kept as soon as it exists. */
    public function recordMission(string $key, int $missionId): void
    {
        $installation = $this->installation ?? ['refs' => [], 'prints' => 0];
        $installation['missions'] = [...$installation['missions'] ?? [], $key => $missionId];
        $this->installation = $installation;
    }

    /** @return array<string, int> the missions it created, by their key */
    public function getMissions(): array
    {
        return $this->installation['missions'] ?? [];
    }

    /** Its missions were deleted: the template went back before it. */
    public function forgetMissions(): void
    {
        if (null !== $this->installation) {
            unset($this->installation['missions']);
        }
    }

    /** @return array<string, string> the sales' numbers by `ref` */
    public function getRefs(): array
    {
        return $this->installation['refs'] ?? [];
    }

    public function isPrinting(): bool
    {
        return null !== $this->printRequestedAt;
    }

    public function getPrintRequestedAt(): ?\DateTimeImmutable
    {
        return $this->printRequestedAt;
    }

    public function markPrinted(): void
    {
        $this->printRequestedAt = null;
        $this->printFailures = null;
    }

    /**
     * A print pass that printed nothing. The page of the construction runs passes while it is looked at, far more often
     * than the scheduled command: the tries count only once they lasted, so that Gotenberg away a few minutes stops nothing.
     */
    public function notePrintFailure(\DateTimeImmutable $at): void
    {
        if (null === $this->printFailures) {
            $this->printRequestedAt = $at;
        }
        $this->printFailures = ($this->printFailures ?? 0) + 1;
        if ($this->printFailures >= self::PRINT_TRIES && null !== $this->printRequestedAt && $at >= $this->printRequestedAt->modify(self::PRINT_PATIENCE)) {
            $this->printRequestedAt = null;
        }
    }

    /** Peyra stopped trying to print its pièces: some may never have been. */
    public function isPrintStopped(): bool
    {
        return DossierBuildChunkState::Installed === $this->state && null === $this->printRequestedAt && null !== $this->printFailures;
    }

    /** Published without the pièces it still prints, as its author accepted (DossierBuilds::publish()): nothing is printed in a published template. */
    public function stopPrint(): void
    {
        if ($this->isPrinting()) {
            $this->printRequestedAt = null;
            $this->printFailures ??= 0;
        }
    }

    /** « Réessayer l'impression »: the tries start again from nothing. */
    public function retryPrint(\DateTimeImmutable $at): void
    {
        if ($this->isPrintStopped()) {
            $this->printRequestedAt = $at;
            $this->printFailures = null;
        }
    }

    /** A pass that printed something: the failures before it were passing ones. */
    public function notePrintProgress(): void
    {
        $this->printFailures = null;
    }

    public function getPrintFailures(): int
    {
        return $this->printFailures ?? 0;
    }

    /** The template went back to a step point: what this chunk printed may be gone, the print pass looks again. */
    public function requestPrintsAgain(\DateTimeImmutable $at): void
    {
        if (($this->installation['prints'] ?? 0) > 0) {
            $this->printRequestedAt = $at;
            $this->printFailures = null;
        }
    }
}
