<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\EInvoicing\EInvoicingFacts;
use App\Service\Payroll\Employee\EmployeeFacts;
use App\Service\Payroll\Filing\SocialFilingFacts;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A mission's answer key (step 2.9b; design-ux.md § 3.3 « Corrigé », conception § 6): the teacher
 * plays the mission in a copy of its template (`dossier`, kind AnswerKey, theirs alone), then
 * « Enregistrer comme corrigé » reads that copy into the data below, which the compared correction
 * (step 2.11) reads. **Never shown to a student**: named only where AnswerKeyStaysHomeTest allows.
 *
 * The recorded data - a stable shape, written by AnswerKeyReading only:
 *
 * - `entries`: every entry of the copy that its starting state did not hold (`baseline`: the
 *   fingerprints of the template's entries when the copy was made) - an entry written, or a draft of
 *   the template validated or changed -, in the copy's order (journal, date, id). Each: `journal`
 *   (code), `date` (Y-m-d), `document` (the pièce reference), `label`, `state` (EntryState value),
 *   `fingerprint` and `lines` - `account` (number), `thirdParty` (code, or null), `label`, `debit` and
 *   `credit` (cents), `optional` (a tolerance: the line may be missing).
 * - `pieces`: every pièce of the copy that has arrived: `number`, `type` (DocumentType value),
 *   `duplicate` (the second arrival of a doublon), `thirdParty` (code), `state` the teacher left it
 *   in (DocumentState value: posted, discarded…) and `entry` (index in `entries` of the entry it was
 *   posted to, null when none of them). What a pièce hides - the right read data, the slipped errors
 *   - stays on the pièce itself (Document::$answerKey, step 2.2b), copied with every dossier.
 * - `queries` (step 5.6): by task key, the SQL text of the query the teacher joined to that task in
 *   the copy (Requêteur SQL › « Joindre à la mission »). The correction runs it on the student's
 *   base and compares the results; the student's query is never run on the server.
 * - `einvoicing` (step 6.3j2): what the copy did on the simulated platform beyond what it held when it was made
 *   (`einvoicingBaseline`, the keys EInvoicingFacts::keys() gives) - the invoices it deposited (number, customer),
 *   the buyer's answers it gave to the invoices it received (number, seller, answer, motive of a refusal), the
 *   e-reporting periods it filed and had accepted (period, lines) -, as EInvoicingFacts reads them; null when
 *   recorded before that step.
 * - `payroll` (lot 9, step 9A.12): the employees whose level, trial period, exit or indemnity of the last payslip the
 *   copy changed since it was made (`payrollBaseline`, the same reading then), each field it did not change null, as
 *   EmployeeFacts reads them; null when recorded before that step.
 * - `socialFilings` (lot 13): the filings on the simulated social portal the copy added to those it held when it was
 *   made (`socialFilingBaseline`), as SocialFilingFacts reads them, the accepted ones alone; null when recorded before
 *   step 13.5: nothing is then compared.
 * - Tolerances: `equivalentAccounts` (groups of account numbers accepted for one another) and
 *   `dateWindowDays` (an entry dated that many days before or after the expected date still matches).
 *
 * @phpstan-type ExpectedLine array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional: bool}
 *
 * @phpstan-import-type Facts from EInvoicingFacts
 * @phpstan-import-type FactKeys from EInvoicingFacts
 * @phpstan-import-type EmployeeFact from EmployeeFacts
 * @phpstan-import-type SocialFact from SocialFilingFacts
 *
 * @phpstan-type ExpectedEntry array{fingerprint: string, journal: string, date: string, document: string, label: string, state: string, lines: list<ExpectedLine>}
 * @phpstan-type ExpectedPiece array{number: string, type: string, duplicate: bool, thirdParty: ?string, state: string, entry: ?int}
 */
#[ORM\Entity(repositoryClass: MissionAnswerKeyRepository::class)]
#[ORM\Table(name: 'mission_answer_key')]
class MissionAnswerKey
{
    public const int DATE_WINDOW_MAX = 31;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Mission $mission;

    /** The copy the teacher plays the mission in; null once it was deleted (the record stays). */
    #[ORM\OneToOne]
    #[ORM\JoinColumn(unique: true, onDelete: 'SET NULL')]
    private ?Dossier $dossier;

    /** @var list<string> fingerprints of the copy's entries when it was made, one per entry */
    #[ORM\Column(type: Types::JSON)]
    private array $baseline;

    /** @var list<ExpectedEntry> */
    #[ORM\Column(type: Types::JSON)]
    private array $entries = [];

    /** @var list<ExpectedPiece> */
    #[ORM\Column(type: Types::JSON)]
    private array $pieces = [];

    /** @var array<string, string> by task key */
    #[ORM\Column(type: Types::JSON)]
    private array $queries = [];

    /** @var FactKeys|null the copy's e-invoicing when it was made; null when played before step 6.3j2 */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $einvoicingBaseline = null;

    /** @var Facts|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $einvoicing = null;

    /** @var list<EmployeeFact>|null the copy's employees when it was made; null when played before step 9A.12 */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $payrollBaseline = null;

    /** @var list<EmployeeFact>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $payroll = null;

    /** @var list<SocialFact>|null the filings the copy held when it was made; null when played before step 13.5 */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $socialFilingBaseline = null;

    /** @var list<SocialFact>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $socialFilings = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $recordedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $recordedBy = null;

    /**
     * « J'ai relu le corrigé » (conception § 17.13.2, step 10.16b): an answer key recorded by Peyra from Claude's gestures
     * waits for its author's review before the mission is given; one the teacher recorded at the screen is reviewed by
     * that very gesture. Recording again from gestures clears it.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $reviewedBy = null;

    /** @var list<list<string>> */
    #[ORM\Column(type: Types::JSON)]
    private array $equivalentAccounts = [];

    #[ORM\Column(type: Types::SMALLINT)]
    private int $dateWindowDays = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<string>       $baseline
     * @param FactKeys           $einvoicingBaseline
     * @param list<EmployeeFact> $payrollBaseline
     * @param list<SocialFact>   $socialFilingBaseline
     */
    public function __construct(Mission $mission, Dossier $dossier, array $baseline, array $einvoicingBaseline, array $payrollBaseline, array $socialFilingBaseline, \DateTimeImmutable $createdAt)
    {
        $this->mission = $mission;
        $this->dossier = $dossier;
        $this->baseline = $baseline;
        $this->einvoicingBaseline = $einvoicingBaseline;
        $this->payrollBaseline = $payrollBaseline;
        $this->socialFilingBaseline = $socialFilingBaseline;
        $this->createdAt = $createdAt;
    }

    /**
     * The same answer key for a copy of its mission (step 12.4), over a copy of its dossier: the tasks of a duplicate keep
     * their keys, so the queries follow; read again and recorded by whoever duplicates it, who may change it.
     */
    public function copyFor(Mission $mission, Dossier $dossier, User $by, \DateTimeImmutable $at): self
    {
        $copy = clone $this;
        $copy->id = null;
        $copy->mission = $mission;
        $copy->dossier = $dossier;
        $copy->createdAt = $at;
        $copy->recordedBy = $copy->reviewedBy = $by;
        $copy->recordedAt = $copy->reviewedAt = $at;

        return $copy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMission(): Mission
    {
        return $this->mission;
    }

    public function getDossier(): ?Dossier
    {
        return $this->dossier;
    }

    /** @return list<string> */
    public function getBaseline(): array
    {
        return $this->baseline;
    }

    /** @return list<ExpectedEntry> */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /** @return list<ExpectedPiece> */
    public function getPieces(): array
    {
        return $this->pieces;
    }

    /** @return array<string, string> the reference query of each task, by task key */
    public function getQueries(): array
    {
        return $this->queries;
    }

    /** @return FactKeys what the copy held on the platform when it was made (nothing known before step 6.3j2) */
    public function getEInvoicingBaseline(): array
    {
        return $this->einvoicingBaseline ?? ['issued' => [], 'received' => [], 'filings' => []];
    }

    /** @return Facts|null what the answer key expects on the platform; null when recorded before step 6.3j2 */
    public function getEInvoicing(): ?array
    {
        return $this->einvoicing;
    }

    /** @return list<EmployeeFact>|null the copy's employees when it was made; null when played before step 9A.12 (nothing is then compared) */
    public function getPayrollBaseline(): ?array
    {
        return $this->payrollBaseline;
    }

    /** @return list<EmployeeFact>|null what the answer key expects of the employees; null when recorded before step 9A.12 */
    public function getPayroll(): ?array
    {
        return $this->payroll;
    }

    /** @return list<SocialFact> the filings the copy held when it was made: none before step 13.5, when no released version had the portal */
    public function getSocialFilingBaseline(): array
    {
        return $this->socialFilingBaseline ?? [];
    }

    /** @return list<SocialFact>|null what the answer key expects on the social portal; null when recorded before step 13.5 */
    public function getSocialFilings(): ?array
    {
        return $this->socialFilings;
    }

    public function isRecorded(): bool
    {
        return null !== $this->recordedAt;
    }

    public function getRecordedAt(): ?\DateTimeImmutable
    {
        return $this->recordedAt;
    }

    public function getRecordedBy(): ?User
    {
        return $this->recordedBy;
    }

    /** @return list<list<string>> */
    public function getEquivalentAccounts(): array
    {
        return $this->equivalentAccounts;
    }

    public function getDateWindowDays(): int
    {
        return $this->dateWindowDays;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param list<string>       $baseline
     * @param FactKeys           $einvoicingBaseline
     * @param list<EmployeeFact> $payrollBaseline
     * @param list<SocialFact>   $socialFilingBaseline
     */
    public function playIn(Dossier $dossier, array $baseline, array $einvoicingBaseline, array $payrollBaseline, array $socialFilingBaseline): void
    {
        $this->dossier = $dossier;
        $this->baseline = $baseline;
        $this->einvoicingBaseline = $einvoicingBaseline;
        $this->payrollBaseline = $payrollBaseline;
        $this->socialFilingBaseline = $socialFilingBaseline;
    }

    /**
     * @param list<ExpectedEntry>   $entries
     * @param list<ExpectedPiece>   $pieces
     * @param array<string, string> $queries    by task key
     * @param Facts                 $einvoicing
     * @param list<EmployeeFact>    $payroll
     * @param list<SocialFact>      $socialFilings
     */
    public function record(array $entries, array $pieces, array $queries, array $einvoicing, array $payroll, array $socialFilings, User|string $by, \DateTimeImmutable $at, bool $reviewed = true): void
    {
        $this->entries = $entries;
        $this->pieces = $pieces;
        $this->queries = $queries;
        $this->einvoicing = $einvoicing;
        $this->payroll = $payroll;
        $this->socialFilings = $socialFilings;
        $this->recordedBy = $by instanceof User ? $by : null;
        $this->recordedAt = $at;
        $this->reviewedAt = $reviewed ? $at : null;
        $this->reviewedBy = $reviewed && $by instanceof User ? $by : null;
    }

    public function review(User $by, \DateTimeImmutable $at): void
    {
        $this->reviewedBy = $by;
        $this->reviewedAt = $at;
    }

    /** Recorded by Peyra from Claude's gestures and not yet read again by its author. */
    public function awaitsReview(): bool
    {
        return null !== $this->recordedAt && null === $this->reviewedAt;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function getReviewedBy(): ?User
    {
        return $this->reviewedBy;
    }

    /**
     * @param list<list<string>> $equivalentAccounts
     * @param list<ExpectedEntry> $entries            the same entries, their lines' `optional` set
     */
    public function tolerate(array $equivalentAccounts, int $dateWindowDays, array $entries): void
    {
        $this->equivalentAccounts = $equivalentAccounts;
        $this->dateWindowDays = $dateWindowDays;
        $this->entries = $entries;
    }
}
