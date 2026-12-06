<?php

declare(strict_types=1);

namespace App\Entity\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Enum\EInvoicing\CompanySize;
use App\Repository\EInvoicing\EInvoicingSettingsRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A dossier's e-invoicing settings (Pièces › Factures électroniques › Réglages, lot 6, step 6.3a): the
 * size of its company, the day it enters the issuing of electronic invoices and the day it enters the
 * e-reporting - null: the legal day of its size, read at the dossier's date -, and the simulated
 * approved platform it works with, its name and its fictitious registration number. A dossier without
 * a row is a PME on the legal calendar. EInvoicingSettingsSheet is the only writer.
 */
#[ORM\Entity(repositoryClass: EInvoicingSettingsRepository::class)]
#[ORM\Table(name: 'einvoicing_settings')]
#[ORM\UniqueConstraint(name: 'uniq_einvoicing_settings_dossier', columns: ['dossier_id'])]
class EInvoicingSettings implements DossierOwned
{
    use DossierOwnedTrait;

    public const string DEFAULT_PLATFORM_NAME = 'Plateforme agréée simulée';
    public const string DEFAULT_PLATFORM_NUMBER = '0238';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 8, enumType: CompanySize::class)]
    private CompanySize $companySize = CompanySize::Small;

    /** The day it issues electronic invoices from; null: the legal day of its size. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $issuingFrom = null;

    /** The day it e-reports from; null: the legal day of its size. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $eReportingFrom = null;

    #[ORM\Column(length: 60)]
    private string $platformName = self::DEFAULT_PLATFORM_NAME;

    /** Four capitals or digits, fictitious. */
    #[ORM\Column(length: 4)]
    private string $platformNumber = self::DEFAULT_PLATFORM_NUMBER;

    public function __construct(Dossier $dossier)
    {
        $this->dossier = $dossier;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCompanySize(): CompanySize
    {
        return $this->companySize;
    }

    public function getIssuingFrom(): ?\DateTimeImmutable
    {
        return $this->issuingFrom;
    }

    public function getEReportingFrom(): ?\DateTimeImmutable
    {
        return $this->eReportingFrom;
    }

    public function getPlatformName(): string
    {
        return $this->platformName;
    }

    public function getPlatformNumber(): string
    {
        return $this->platformNumber;
    }

    public function describe(CompanySize $companySize, ?\DateTimeImmutable $issuingFrom, ?\DateTimeImmutable $eReportingFrom, string $platformName, string $platformNumber): void
    {
        $this->companySize = $companySize;
        $this->issuingFrom = $issuingFrom;
        $this->eReportingFrom = $eReportingFrom;
        $this->platformName = $platformName;
        $this->platformNumber = $platformNumber;
    }
}
