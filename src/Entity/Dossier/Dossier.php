<?php

declare(strict_types=1);

namespace App\Entity\Dossier;

use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Shared\BtsProcess;
use App\Repository\Dossier\DossierRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A fictitious company kept in Peyra (conception § 4): the unit every business row belongs to
 * (DossierOwned), opened at `/d/{dossier}` once DossierVoter lets the person in.
 *
 * **A dossier belongs to the student, not to the class** (conception § 3 bis): a student's dossier
 * names its owner, a group's dossier its members (DossierMember), a template its author - or nobody,
 * for the common library the administrators keep. Its school year is the one it was made in, which
 * « Mes dossiers » groups by; it never moves with the student's class.
 *
 * **The dossier's date** is its own clock (DossierClock), moved by a teacher (DossierDates): no
 * business calculation reads the server's. The real times kept here (`createdAt`, `dateMovedAt`,
 * `lastVisitedAt`) serve the audit trail and the screens, never a calculation.
 */
#[ORM\Entity(repositoryClass: DossierRepository::class)]
#[ORM\Table(name: 'dossier')]
#[ORM\Index(name: 'idx_dossier_kind', columns: ['kind'])]
class Dossier
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16, enumType: DossierKind::class)]
    private DossierKind $kind;

    #[ORM\Embedded(class: Company::class)]
    private Company $company;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dossierDate;

    /** The real time the date last moved. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dateMovedAt = null;

    /** The date moved and no student holding the dossier has opened it since: their chip flashes once. */
    #[ORM\Column]
    private bool $dateMoveUnseen = false;

    /** The student of a student's dossier, the author of a template; null for a group's dossier and the common library. */
    #[ORM\ManyToOne]
    private ?User $owner;

    /** The school year the dossier was made in; « Mes dossiers » groups by it. */
    #[ORM\ManyToOne]
    private ?SchoolYear $schoolYear;

    /** The template it was copied from (origin), if any. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Dossier $sourceTemplate = null;

    /**
     * The teacher who distributed it (origin): they keep reading the missions they gave, even once
     * they no longer teach the student (conception § 3 bis).
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $distributedBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Null when a command made it (app:demo:install). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $createdBy;

    /**
     * The reference chart its plan of accounts was copied from (« pcg-2026 », ReferenceCharts);
     * null while it has no plan.
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $chartCode = null;

    /**
     * The day its regulatory values were noted down (step 9D.5b): what the files make take effect later in the same calendar
     * year is not read in it (DossierRegulatory). Peyra's three first companies and the dossiers made before that step have
     * 30/11/2026, and keep in December the minimum wage their missions and answer keys were written with. Null, the rule:
     * every value is read. Every copy inherits it.
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $regulatoryAsOf = null;

    /** The last time its student (or a member of its group) opened it: « dernier passage ». */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastVisitedAt = null;

    /**
     * A template's card in the library (lot 1, step 1.8): its title (« Vasseur, à-nouveaux 2026 »,
     * the company's name when empty), what it is for, the year it is written for and the processes
     * of the référentiel it covers. Kept on the other kinds as it was copied, never shown there.
     */
    /**
     * A template a FEC is being written into, in the background (step 1.10b): nobody opens it, the
     * library does not list it, until the import's last pass.
     */
    #[ORM\Column]
    private bool $importing = false;

    /**
     * A template a construction « Avec Claude » makes (conception § 17.5.1, step 10.6): where it stands, until it is
     * published (null then, and on every other dossier). Never shared, duplicated nor distributed while it has one
     * (TemplateVoter); read only while built or checked (DossierRouteListener).
     */
    #[ORM\Column(length: 16, nullable: true, enumType: DossierBuildState::class)]
    private ?DossierBuildState $buildState = null;

    /**
     * A template of the common library Peyra delivers (step 12.4): its source and which of its two templates it is
     * (« demo:first », then its version from the second on, « alveole:year:2 », DemoInstaller::deliveryKey()). The delivered missions find their template
     * by it, whatever its card says since. Null on every other dossier - a copy included -, and on the templates installed
     * before step 12.4.
     */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $deliveredAs = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $libraryTitle = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $libraryDescription = null;

    #[ORM\Column(length: 8, nullable: true, enumType: TemplateLevel::class)]
    private ?TemplateLevel $libraryLevel = null;

    /** @var list<string> BtsProcess values, in the référentiel's order */
    #[ORM\Column(type: Types::JSON)]
    private array $libraryProcesses = [];

    public function __construct(DossierKind $kind, Company $company, \DateTimeImmutable $dossierDate, ?User $owner, ?SchoolYear $schoolYear, \DateTimeImmutable $createdAt, ?User $createdBy)
    {
        $fits = match ($kind) {
            DossierKind::Student => null !== $owner && $owner->isStudent(),
            DossierKind::Template => null === $owner || $owner->isTeacher(),
            DossierKind::AnswerKey => null === $owner || $owner->isTeacher(),
            DossierKind::Group, DossierKind::Snapshot, DossierKind::SageDeposit => null === $owner,
        };
        if (!$fits) {
            throw new \LogicException('A student’s dossier belongs to a student, a template to a teacher or to nobody, an answer key to a teacher or to nobody (a delivered mission’s), a group’s dossier, a restore point and a Sage deposit to nobody.');
        }
        $this->kind = $kind;
        $this->company = $company;
        $this->dossierDate = $dossierDate->setTime(0, 0);
        $this->owner = $owner;
        $this->schoolYear = $schoolYear;
        $this->createdAt = $createdAt;
        $this->createdBy = $createdBy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): DossierKind
    {
        return $this->kind;
    }

    public function isTemplate(): bool
    {
        return DossierKind::Template === $this->kind;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    /** CompanySheet checks the fiche before it is replaced. */
    public function describeCompany(Company $company): void
    {
        $this->company = $company;
    }

    /** « Menuiserie Vasseur SARL » */
    public function getName(): string
    {
        return $this->company->getName();
    }

    public function getDossierDate(): \DateTimeImmutable
    {
        return $this->dossierDate;
    }

    public function getDateMovedAt(): ?\DateTimeImmutable
    {
        return $this->dateMovedAt;
    }

    /** DossierDates is the one caller: it writes the change to the dossier's history and the audit trail. */
    public function moveDate(\DateTimeImmutable $to, \DateTimeImmutable $at): void
    {
        $this->dossierDate = $to->setTime(0, 0);
        $this->dateMovedAt = $at;
        $this->dateMoveUnseen = true;
    }

    public function isDateMoveUnseen(): bool
    {
        return $this->dateMoveUnseen;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function getSchoolYear(): ?SchoolYear
    {
        return $this->schoolYear;
    }

    public function getSourceTemplate(): ?Dossier
    {
        return $this->sourceTemplate;
    }

    public function getDistributedBy(): ?User
    {
        return $this->distributedBy;
    }

    /** The origin of a copy: the template it comes from and the teacher who handed it out. */
    public function comesFrom(?Dossier $template, ?User $distributedBy): void
    {
        if (null !== $template && !$template->isTemplate()) {
            throw new \LogicException('A dossier is copied from a template.');
        }
        $this->sourceTemplate = $template;
        $this->distributedBy = $distributedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getChartCode(): ?string
    {
        return $this->chartCode;
    }

    /** ChartInstaller is the caller, when it copies a reference chart into the empty plan. */
    public function usesChart(string $code): void
    {
        $this->chartCode = $code;
    }

    public function getRegulatoryAsOf(): ?\DateTimeImmutable
    {
        return $this->regulatoryAsOf;
    }

    /** Whether that day is one its noted values apply to: after them, in the same calendar year; from the 1st of January, never. */
    public function keepsNotedRegulatoryValuesOn(\DateTimeImmutable $day): bool
    {
        return null !== $this->regulatoryAsOf && $day > $this->regulatoryAsOf && $day->format('Y') === $this->regulatoryAsOf->format('Y');
    }

    /** DemoInstaller is the caller, before anything is calculated in it: a dossier never changes its values afterwards. */
    public function notesRegulatoryValuesOf(?\DateTimeImmutable $day): void
    {
        $this->regulatoryAsOf = $day?->setTime(0, 0);
    }

    /**
     * What a copy carries of the dossier's own row (App\Service\Dossier\Copy\DossierCopier): the
     * company's fiche, the chart its plan came from and the day its regulatory values were noted
     * down. Never its kind, owner, year, origin, date nor its library card: those say what the copy is, not what it holds.
     */
    public function takeContentOf(self $source): void
    {
        $this->company = $source->company;
        $this->chartCode = $source->chartCode;
        $this->regulatoryAsOf = $source->regulatoryAsOf;
    }

    public function isImporting(): bool
    {
        return $this->importing;
    }

    public function markImporting(): void
    {
        $this->importing = true;
    }

    public function markImported(): void
    {
        $this->importing = false;
    }

    public function getBuildState(): ?DossierBuildState
    {
        return $this->buildState;
    }

    /** Whether Peyra alone writes in it: a construction installs or checks it. */
    public function isBuildReadOnly(): bool
    {
        return true === $this->buildState?->isReadOnly();
    }

    /** Its construction's state, null once published (DossierBuild keeps it in step). */
    public function enterBuild(?DossierBuildState $state): void
    {
        if (null !== $state && DossierKind::Template !== $this->kind) {
            throw new \LogicException('A construction makes a template.');
        }
        $this->buildState = DossierBuildState::Published === $state ? null : $state;
    }

    public function getDeliveredAs(): ?string
    {
        return $this->deliveredAs;
    }

    /** DemoInstaller is the caller. */
    public function deliverAs(string $key): void
    {
        $this->deliveredAs = $key;
    }

    /** The card's title, or the company's name when it has none. */
    public function getLibraryTitle(): string
    {
        return $this->libraryTitle ?? $this->company->getName();
    }

    public function hasOwnLibraryTitle(): bool
    {
        return null !== $this->libraryTitle;
    }

    public function getLibraryDescription(): ?string
    {
        return $this->libraryDescription;
    }

    public function getLibraryLevel(): ?TemplateLevel
    {
        return $this->libraryLevel;
    }

    /** @return list<BtsProcess> */
    public function getLibraryProcesses(): array
    {
        $processes = [];
        foreach (BtsProcess::cases() as $process) {
            if (\in_array($process->value, $this->libraryProcesses, true)) {
                $processes[] = $process;
            }
        }

        return $processes;
    }

    /**
     * App\Service\Dossier\Library\TemplateCards is the caller, once it checked the card.
     *
     * @param list<BtsProcess> $processes
     */
    public function describeInLibrary(?string $title, ?string $description, ?TemplateLevel $level, array $processes): void
    {
        $this->libraryTitle = $title;
        $this->libraryDescription = $description;
        $this->libraryLevel = $level;
        $this->libraryProcesses = array_values(array_map(static fn (BtsProcess $process): string => $process->value, array_filter(BtsProcess::cases(), static fn (BtsProcess $process): bool => \in_array($process, $processes, true))));
    }

    public function getLastVisitedAt(): ?\DateTimeImmutable
    {
        return $this->lastVisitedAt;
    }

    /** A student holding it opened it: « dernier passage », and the move of its date is seen. */
    public function visited(\DateTimeImmutable $at): void
    {
        $this->lastVisitedAt = $at;
        $this->dateMoveUnseen = false;
    }
}
