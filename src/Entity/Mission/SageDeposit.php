<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Mission\SageDepositState;
use App\Repository\Mission\SageDepositRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A Sage export deposited for a copy on a mission played on Sage (lot 8, step 8.3; conception
 * § 15): the file - read whole before it was recorded, kept compressed for the history and for
 * « Réimporter » -, its SHA-256, who deposited it for which copy and when (real time), whether it
 * was late, where it stands, and once made the read-only dossier it became (DossierKind::SageDeposit).
 * Global: above the dossiers like the mission's progress. Written by SageDeposits alone.
 *
 * A later deposit of the same copy replaces it: its dossier is deleted, the line stays as history
 * (state « Remplacé », no dossier).
 *
 * The report (`report`, JSON), written when the file is read and again when the deposit is made:
 *
 * - `written`, `present`, `absent`: entries written into the deposit, the file's entries « déjà dans
 *   le dossier de départ », the copy's entries « absentes de l'export »;
 * - `absentEntries` (optional, older reports lack it): the first MAX_ABSENT of those copy entries, {journal, date (Y-m-d), piece};
 * - `setAside`: list of {line, journal, date (Y-m-d), piece, label, reason (SageSetAsideReason), message};
 * - `created`: {accounts: list<{number, label}>, thirdParties: list<{code, name}>, journals: list<{code, label}>};
 * - `codes` (optional, older reports lack it; read by SageCorrespondenceBoard): every code of Sage the file met, as {kind (SageCodeKind),
 *   code, label, rule (SageMatch the rule alone gives), ruleTarget, applied (SageMatch applied with the mission's decisions of the day), appliedTarget};
 * - `ignoredZones`: the zones of the file beyond the eighteen; `regrouped`: the entries are the
 *   regrouping by journal, day and pièce; `separator` and `encoding` as read.
 *
 * @phpstan-type DepositReport array{written: int, present: int, absent: int, absentEntries?: list<array{journal: string, date: string, piece: string}>, setAside: list<array{line: int, journal: string, date: string, piece: string, label: string, reason: string, message: string}>, created: array{accounts: list<array{number: string, label: string}>, thirdParties: list<array{code: string, name: string}>, journals: list<array{code: string, label: string}>}, codes?: list<array{kind: string, code: string, label: string, rule: string, ruleTarget: ?string, applied: string, appliedTarget: ?string}>, ignoredZones: list<string>, regrouped: bool, separator: string, encoding: string}
 */
#[ORM\Entity(repositoryClass: SageDepositRepository::class)]
#[ORM\Table(name: 'sage_deposit')]
#[ORM\Index(name: 'idx_sage_deposit_state', columns: ['state'])]
class SageDeposit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MissionAssignment $assignment;

    /** The student's (or the group's) copy the deposit is for. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'copy_id', nullable: false, onDelete: 'CASCADE')]
    private Dossier $copy;

    /** The read-only dossier the deposit became; null until made, and once replaced. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'deposit_dossier_id', onDelete: 'SET NULL')]
    private ?Dossier $dossier = null;

    #[ORM\Column(length: 255)]
    private string $fileName;

    /** The file, gzip then base64. */
    #[ORM\Column(type: Types::TEXT, length: 16777215)]
    private string $payload;

    #[ORM\Column(length: 64)]
    private string $sha256;

    /** The student, a member of the group, or a teacher depositing for them. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $depositedBy;

    /** Real time, like a hand-in. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $depositedAt;

    /** Deposited after the mission was due back. */
    #[ORM\Column]
    private bool $late;

    #[ORM\Column(length: 16, enumType: SageDepositState::class)]
    private SageDepositState $state = SageDepositState::Pending;

    /** Why it failed, in the depositor's words. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $failure = null;

    /** @var DepositReport */
    #[ORM\Column(type: Types::JSON)]
    private array $report;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $madeAt = null;

    /** @param DepositReport $report */
    public function __construct(MissionAssignment $assignment, Dossier $copy, string $fileName, string $bytes, User $depositedBy, \DateTimeImmutable $depositedAt, bool $late, array $report)
    {
        $this->assignment = $assignment;
        $this->copy = $copy;
        $this->fileName = mb_substr($fileName, 0, 255);
        $this->payload = base64_encode((string) gzencode($bytes, 6));
        $this->sha256 = hash('sha256', $bytes);
        $this->depositedBy = $depositedBy;
        $this->depositedAt = $depositedAt;
        $this->late = $late;
        $this->report = $report;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAssignment(): MissionAssignment
    {
        return $this->assignment;
    }

    public function getCopy(): Dossier
    {
        return $this->copy;
    }

    public function getDossier(): ?Dossier
    {
        return $this->dossier;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    /** The file as it was sent. */
    public function bytes(): string
    {
        $bytes = gzdecode((string) base64_decode($this->payload, true));
        if (false === $bytes) {
            throw new \LogicException('A deposit keeps its file.');
        }

        return $bytes;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getDepositedBy(): User
    {
        return $this->depositedBy;
    }

    public function getDepositedAt(): \DateTimeImmutable
    {
        return $this->depositedAt;
    }

    public function isLate(): bool
    {
        return $this->late;
    }

    public function getState(): SageDepositState
    {
        return $this->state;
    }

    public function isWaiting(): bool
    {
        return \in_array($this->state, [SageDepositState::Pending, SageDepositState::Making], true);
    }

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    /** @return DepositReport */
    public function getReport(): array
    {
        return $this->report;
    }

    public function getMadeAt(): ?\DateTimeImmutable
    {
        return $this->madeAt;
    }

    /** The background took it: its dossier is being copied and written. */
    public function making(): void
    {
        $this->state = SageDepositState::Making;
        $this->failure = null;
    }

    /**
     * Made: the read-only dossier it became (a reimport made again hands over a new one; the
     * caller deletes the old) and the report of what was written.
     *
     * @param DepositReport $report
     */
    public function ready(Dossier $dossier, array $report, \DateTimeImmutable $at): void
    {
        $this->state = SageDepositState::Ready;
        $this->dossier = $dossier;
        $this->report = $report;
        $this->madeAt = $at;
    }

    /** It could not be made: said on its line. A dossier made before (a reimport that failed) stays readable. */
    public function fail(string $why, \DateTimeImmutable $at): void
    {
        $this->state = SageDepositState::Failed;
        $this->failure = mb_substr($why, 0, 500);
        $this->madeAt = $at;
    }

    /** « Relancer », or « Réimporter » with the correspondences of the day: read and made again. */
    public function requeue(): void
    {
        $this->state = SageDepositState::Pending;
        $this->failure = null;
    }

    /** A later deposit of the same copy is made: this one stays as a line of history. */
    public function replace(): void
    {
        $this->state = SageDepositState::Replaced;
        $this->dossier = null;
    }
}
