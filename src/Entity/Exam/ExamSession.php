<?php

declare(strict_types=1);

namespace App\Entity\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Exam\ExamKind;
use App\Enum\Exam\ExamProduction;
use App\Repository\Exam\ExamSessionRepository;
use App\Service\Exam\ExamSettings;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An exam session (lot 6, step 6.1a; design-ux.md § 4.11): a teacher's mission played by the students
 * of a class of the current year, each in a fresh copy of its template made at the preparation - the
 * session's own Distribution, to which the mission is given (its own MissionAssignment). Global, like the
 * distribution: never a dossier's content, never copied. Its author alone prepares and conducts it
 * (ExamSessionVoter); ExamSessions is its one door.
 *
 * Times are the server's real time, never a dossier's date: an exam is not a business calculation. The
 * scheduled moment is indicative and triggers nothing.
 */
#[ORM\Entity(repositoryClass: ExamSessionRepository::class)]
#[ORM\Table(name: 'exam_session')]
#[ORM\UniqueConstraint(name: 'uniq_exam_session_distribution', columns: ['distribution_id'])]
#[ORM\UniqueConstraint(name: 'uniq_exam_session_assignment', columns: ['assignment_id'])]
#[ORM\UniqueConstraint(name: 'uniq_exam_session_prepare_key', columns: ['prepare_key'])]
class ExamSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SchoolClass $schoolClass;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $author;

    /** The subject. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Mission $mission;

    #[ORM\Column(length: 16, enumType: ExamKind::class)]
    private ExamKind $kind;

    #[ORM\Column(length: 120)]
    private string $title;

    #[ORM\Column]
    private int $durationMinutes;

    /** Real time, indicative: it triggers nothing. */
    #[ORM\Column]
    private \DateTimeImmutable $scheduledAt;

    #[ORM\Column(length: 16, enumType: AssistanceLevel::class)]
    private AssistanceLevel $assistanceLevel;

    #[ORM\Column(length: 16, enumType: AccountingBehaviour::class)]
    private AccountingBehaviour $behaviour;

    /** Shown to the candidates: « calculatrice, plan comptable papier ». */
    #[ORM\Column(length: 500)]
    private string $allowedDocuments;

    /** @var list<string> ExamProduction values */
    #[ORM\Column(type: Types::JSON)]
    private array $productions;

    /** The fresh copies made for it at the preparation. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Distribution $distribution;

    /** The mission given to that distribution. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MissionAssignment $assignment;

    /** The récapitulatif's own key: the same preparation sent twice answers the same session. */
    #[ORM\Column(length: 32)]
    private string $prepareKey;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    /** @var Collection<int, ExamSuspension> read by every candidate's clock (ExamLocks) */
    #[ORM\OneToMany(targetEntity: ExamSuspension::class, mappedBy: 'session')]
    private Collection $suspensions;

    public function __construct(SchoolClass $schoolClass, User $author, Mission $mission, ExamSettings $settings, Distribution $distribution, MissionAssignment $assignment, string $prepareKey, \DateTimeImmutable $createdAt)
    {
        if (!$author->isTeacher() || (!$mission->isCommon() && $mission->getAuthor() !== $author) || $assignment->getDistribution() !== $distribution || $assignment->getMission() !== $mission) {
            throw new \LogicException('A teacher prepares an exam on their own mission or a common one, given to the exam’s distribution.');
        }
        $this->schoolClass = $schoolClass;
        $this->author = $author;
        $this->mission = $mission;
        $this->distribution = $distribution;
        $this->assignment = $assignment;
        $this->prepareKey = $prepareKey;
        $this->createdAt = $createdAt;
        $this->suspensions = new ArrayCollection();
        $this->apply($settings);
    }

    /** The settings, at the preparation or until the first start (ExamSessions::update()). */
    public function apply(ExamSettings $settings): void
    {
        $this->kind = $settings->kind;
        $this->title = $settings->title;
        $this->durationMinutes = $settings->durationMinutes;
        $this->scheduledAt = $settings->scheduledAt;
        $this->assistanceLevel = $settings->level;
        $this->behaviour = $settings->behaviour;
        $this->allowedDocuments = $settings->allowedDocuments;
        $this->productions = array_map(static fn (ExamProduction $production): string => $production->value, $settings->productions);
    }

    /** Closed, once (ExamSessions::close()). */
    public function close(\DateTimeImmutable $at): void
    {
        $this->closedAt ??= $at;
    }

    /** A suspension of the session, kept in the collection every candidate's clock reads (ExamSuspension's constructor). */
    public function recordSuspension(ExamSuspension $suspension): void
    {
        if ($suspension->getSession() !== $this) {
            throw new \LogicException('A suspension is its session’s.');
        }
        $this->suspensions->add($suspension);
    }

    /** The suspension that holds the session now, if any. */
    public function openSuspension(): ?ExamSuspension
    {
        foreach ($this->suspensions as $suspension) {
            if ($suspension->isOpen()) {
                return $suspension;
            }
        }

        return null;
    }

    public function settings(): ExamSettings
    {
        return new ExamSettings($this->kind, $this->title, $this->durationMinutes, $this->scheduledAt, $this->assistanceLevel, $this->behaviour, $this->allowedDocuments, $this->getProductions());
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSchoolClass(): SchoolClass
    {
        return $this->schoolClass;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getMission(): Mission
    {
        return $this->mission;
    }

    public function getKind(): ExamKind
    {
        return $this->kind;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDurationMinutes(): int
    {
        return $this->durationMinutes;
    }

    public function getScheduledAt(): \DateTimeImmutable
    {
        return $this->scheduledAt;
    }

    public function getAssistanceLevel(): AssistanceLevel
    {
        return $this->assistanceLevel;
    }

    public function getBehaviour(): AccountingBehaviour
    {
        return $this->behaviour;
    }

    public function getAllowedDocuments(): string
    {
        return $this->allowedDocuments;
    }

    /** @return list<ExamProduction> */
    public function getProductions(): array
    {
        return ExamProduction::fromValues($this->productions);
    }

    public function getDistribution(): Distribution
    {
        return $this->distribution;
    }

    public function getAssignment(): MissionAssignment
    {
        return $this->assignment;
    }

    public function getPrepareKey(): string
    {
        return $this->prepareKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    /**
     * The suspensions, oldest first (the hand-in's cover says each with its reason).
     *
     * @return list<ExamSuspension>
     */
    public function getSuspensions(): array
    {
        $all = $this->suspensions->toArray();
        usort($all, static fn (ExamSuspension $a, ExamSuspension $b): int => [$a->getStartedAt(), $a->getId()] <=> [$b->getStartedAt(), $b->getId()]);

        return $all;
    }

    /**
     * The suspensions as the clock reads them.
     *
     * @return list<array{int, int|null}> each [start, end or null while open], epoch seconds
     */
    public function suspensionSpans(): array
    {
        $spans = [];
        foreach ($this->suspensions as $suspension) {
            $spans[] = [$suspension->getStartedAt()->getTimestamp(), $suspension->getEndedAt()?->getTimestamp()];
        }

        return $spans;
    }

    public function isSuspended(): bool
    {
        foreach ($this->suspensions as $suspension) {
            if (null === $suspension->getEndedAt()) {
                return true;
            }
        }

        return false;
    }

    public function isClosed(): bool
    {
        return null !== $this->closedAt;
    }
}
