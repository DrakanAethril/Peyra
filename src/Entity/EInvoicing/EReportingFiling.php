<?php

declare(strict_types=1);

namespace App\Entity\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Identity\User;
use App\Entity\Shared\AppendOnly;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingStatus;
use App\Repository\EInvoicing\EReportingFilingRepository;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\Shared\Portal\PortalFault;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One transmission of the e-reporting to the simulated platform (lot 6, step 6.3h): its kind (the transactions),
 * its period, its number « ER-2026-000001 », the content it carried frozen as EReportingContent::toArray() wrote
 * it, the dossier's date it was filed on and the period's deadline, its status - 300 Déposée, or 301 Rejetée and
 * its motives. Append-only: a rejected period is transmitted again by a new row. EReportingFilings is the only
 * writer.
 */
#[ORM\Entity(repositoryClass: EReportingFilingRepository::class)]
#[ORM\Table(name: 'ereporting_filing')]
#[ORM\UniqueConstraint(name: 'uniq_ereporting_filing_number', columns: ['dossier_id', 'number'])]
#[ORM\Index(name: 'idx_ereporting_filing_period', columns: ['dossier_id', 'kind', 'period_start'])]
class EReportingFiling implements DossierOwned, AppendOnly
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16, enumType: EReportingKind::class)]
    private EReportingKind $kind;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodStart;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodEnd;

    #[ORM\Column(length: 16)]
    private string $number;

    /** @var array<mixed> EReportingContent::toArray() */
    #[ORM\Column(type: Types::JSON)]
    private array $content;

    /** The dossier's date it was filed on. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $filedOn;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueOn;

    #[ORM\Column(type: Types::SMALLINT, enumType: EReportingStatus::class)]
    private EReportingStatus $status;

    /** @var list<array{code: string, motive: string, explanation: string}> a 301's motives */
    #[ORM\Column(type: Types::JSON)]
    private array $faults;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $filedBy;

    /** @param list<PortalFault> $faults */
    public function __construct(Dossier $dossier, EReportingKind $kind, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd, string $number, EReportingContent $content, \DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn, array $faults, ?User $filedBy)
    {
        $this->dossier = $dossier;
        $this->kind = $kind;
        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
        $this->number = $number;
        $this->content = $content->toArray();
        $this->filedOn = $filedOn;
        $this->dueOn = $dueOn;
        $this->status = [] === $faults ? EReportingStatus::Deposited : EReportingStatus::Rejected;
        $this->faults = array_map(static fn (PortalFault $fault): array => ['code' => $fault->code, 'motive' => $fault->motive, 'explanation' => $fault->explanation], $faults);
        $this->filedBy = $filedBy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): EReportingKind
    {
        return $this->kind;
    }

    public function getPeriodStart(): \DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function getPeriodEnd(): \DateTimeImmutable
    {
        return $this->periodEnd;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getContent(): EReportingContent
    {
        return EReportingContent::fromArray($this->content);
    }

    public function getFiledOn(): \DateTimeImmutable
    {
        return $this->filedOn;
    }

    public function getDueOn(): \DateTimeImmutable
    {
        return $this->dueOn;
    }

    /** Filed after the period's deadline. */
    public function isLate(): bool
    {
        return $this->filedOn > $this->dueOn;
    }

    public function getStatus(): EReportingStatus
    {
        return $this->status;
    }

    public function isDeposited(): bool
    {
        return EReportingStatus::Deposited === $this->status;
    }

    /** @return list<PortalFault> */
    public function getFaults(): array
    {
        return array_map(static fn (array $fault): PortalFault => new PortalFault($fault['code'], $fault['motive'], $fault['explanation']), $this->faults);
    }

    public function getFiledBy(): ?User
    {
        return $this->filedBy;
    }
}
