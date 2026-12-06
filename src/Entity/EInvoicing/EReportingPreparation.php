<?php

declare(strict_types=1);

namespace App\Entity\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Identity\User;
use App\Enum\EInvoicing\EReportingKind;
use App\Repository\EInvoicing\EReportingPreparationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The draft of a period's transmission (lot 6, step 6.3h, « Enregistrer » F10): what the person changed of what
 * is proposed - the category of a foreign purchase invoice, by its key « supplier's code|number », stable across
 * a copy of the dossier. One per period; EReportingFilings is the only writer.
 */
#[ORM\Entity(repositoryClass: EReportingPreparationRepository::class)]
#[ORM\Table(name: 'ereporting_preparation')]
#[ORM\UniqueConstraint(name: 'uniq_ereporting_preparation_period', columns: ['dossier_id', 'kind', 'period_start'])]
class EReportingPreparation implements DossierOwned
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

    /** @var array<string, string> a purchase's key => the category chosen (LB, PS, LBPS) */
    #[ORM\Column(type: Types::JSON)]
    private array $categories = [];

    /** The dossier's date it was last saved on. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $savedOn;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $savedBy = null;

    public function __construct(Dossier $dossier, EReportingKind $kind, \DateTimeImmutable $periodStart, \DateTimeImmutable $savedOn)
    {
        $this->dossier = $dossier;
        $this->kind = $kind;
        $this->periodStart = $periodStart;
        $this->savedOn = $savedOn;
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

    /** @return array<string, string> */
    public function getCategories(): array
    {
        return $this->categories;
    }

    public function getSavedOn(): \DateTimeImmutable
    {
        return $this->savedOn;
    }

    public function getSavedBy(): ?User
    {
        return $this->savedBy;
    }

    /** @param array<string, string> $categories */
    public function save(array $categories, \DateTimeImmutable $on, ?User $by): void
    {
        $this->categories = $categories;
        $this->savedOn = $on;
        $this->savedBy = $by;
    }
}
