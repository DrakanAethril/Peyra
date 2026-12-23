<?php

declare(strict_types=1);

namespace App\Entity\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Identity\User;
use App\Entity\Shared\AppendOnly;
use App\Enum\Payroll\SocialFilingNature;
use App\Enum\Payroll\SocialFilingStatus;
use App\Enum\Payroll\SocialFilingType;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledEvent;
use App\Service\Payroll\Filing\FiledReturn;
use App\Service\Payroll\Filing\FiledSickLeave;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\SocialAnomaly;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One filing on the simulated social portal (lot 13, § 5.1): the DSN of a month (`periodStart` its first day), or an
 * event reported about one employee (`employeeNumber`, the event's month). Its number « DSN-2026-000001 » runs across
 * the four natures; `sequence` is the rank a DSN carries (SocialFilings); `replacesNumber` names the accepted filing it
 * takes the place of. `content` is all the declaration says, frozen - matricules and numbers, never a database id, so
 * that a copy of the dossier takes it as it is. Its status is the portal's answer; `faults`, the anomalies of both lists.
 *
 * Append-only: a correction is a new filing. « Replaced » and « late » are read, never stored. SocialFilings is the only
 * writer.
 *
 * @phpstan-type FaultData array{code: string, motive: string, explanation: string, employees: list<string>}
 */
#[ORM\Entity(repositoryClass: SocialFilingRepository::class)]
#[ORM\Table(name: 'social_filing')]
#[ORM\UniqueConstraint(name: 'uniq_social_filing_number', columns: ['dossier_id', 'number'])]
#[ORM\Index(name: 'idx_social_filing_period', columns: ['dossier_id', 'nature', 'period_start'])]
class SocialFiling implements DossierOwned, AppendOnly
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16, enumType: SocialFilingNature::class)]
    private SocialFilingNature $nature;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodStart;

    /** The matricule of the employee an event is about; null for the DSN of a month. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $employeeNumber;

    #[ORM\Column(length: 16, enumType: SocialFilingType::class)]
    private SocialFilingType $type;

    #[ORM\Column]
    private int $sequence;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $replacesNumber;

    #[ORM\Column(length: 16)]
    private string $number;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $content;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $filedOn;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueOn;

    #[ORM\Column(length: 16, enumType: SocialFilingStatus::class)]
    private SocialFilingStatus $status;

    /** @var list<FaultData> */
    #[ORM\Column(type: Types::JSON)]
    private array $faults;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $filedBy;

    /**
     * @param array<string, mixed> $content
     * @param list<SocialAnomaly>  $anomalies
     */
    public function __construct(Dossier $dossier, SocialFilingNature $nature, \DateTimeImmutable $periodStart, ?string $employeeNumber, string $number, int $sequence, ?string $replacesNumber, array $content, \DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn, array $anomalies, ?User $filedBy)
    {
        $this->dossier = $dossier;
        $this->nature = $nature;
        $this->periodStart = $periodStart;
        $this->employeeNumber = $employeeNumber;
        $this->type = null === $replacesNumber ? SocialFilingType::Normal : SocialFilingType::Replace;
        $this->sequence = $sequence;
        $this->replacesNumber = $replacesNumber;
        $this->number = $number;
        $this->content = $content;
        $this->filedOn = $filedOn;
        $this->dueOn = $dueOn;
        $this->status = MonthlyFilingControls::rejects($anomalies) ? SocialFilingStatus::Rejected : SocialFilingStatus::Accepted;
        $this->faults = array_map(static fn (SocialAnomaly $anomaly): array => $anomaly->toArray(), $anomalies);
        $this->filedBy = $filedBy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNature(): SocialFilingNature
    {
        return $this->nature;
    }

    public function getPeriodStart(): \DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function getEmployeeNumber(): ?string
    {
        return $this->employeeNumber;
    }

    public function getType(): SocialFilingType
    {
        return $this->type;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getReplacesNumber(): ?string
    {
        return $this->replacesNumber;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    /** @return array<string, mixed> all the declaration says, as its nature's content class wrote it */
    public function getContent(): array
    {
        return $this->content;
    }

    /** What the DSN of a month declared. */
    public function getMonthlyContent(): MonthlyFilingContent
    {
        if (SocialFilingNature::Monthly !== $this->nature) {
            throw new \LogicException('An event is not the DSN of a month.');
        }

        return MonthlyFilingContent::fromArray($this->content);
    }

    /** What an event reported says. */
    public function getEvent(): FiledEvent
    {
        return match ($this->nature) {
            SocialFilingNature::SickLeave => FiledSickLeave::fromArray($this->content),
            SocialFilingNature::EarlyReturn => FiledReturn::fromArray($this->content),
            SocialFilingNature::ContractEnd => FiledContractEnd::fromArray($this->content),
            SocialFilingNature::Monthly => throw new \LogicException('The DSN of a month is not an event.'),
        };
    }

    public function isMonthly(): bool
    {
        return SocialFilingNature::Monthly === $this->nature;
    }

    public function getFiledOn(): \DateTimeImmutable
    {
        return $this->filedOn;
    }

    public function getDueOn(): \DateTimeImmutable
    {
        return $this->dueOn;
    }

    /** Filed after its due date. */
    public function isLate(): bool
    {
        return $this->filedOn > $this->dueOn;
    }

    public function getStatus(): SocialFilingStatus
    {
        return $this->status;
    }

    public function isAccepted(): bool
    {
        return SocialFilingStatus::Accepted === $this->status;
    }

    /** @return list<SocialAnomaly> */
    public function getAnomalies(): array
    {
        return array_map(SocialAnomaly::fromArray(...), $this->faults);
    }

    public function getFiledBy(): ?User
    {
        return $this->filedBy;
    }
}
