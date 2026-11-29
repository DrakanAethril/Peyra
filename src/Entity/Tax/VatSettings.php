<?php

declare(strict_types=1);

namespace App\Entity\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Enum\Tax\VatRegime;
use App\Repository\Tax\VatSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A dossier's VAT settings (Fiscalité › TVA › Réglages, step 3.1a): its regime, whether its services
 * opted for VAT on debits, its deduction coefficient (shown on line 22A when it is not 100 %). A
 * dossier without a row is at the réel normal, monthly, on receipts for services, at 100 %.
 */
#[ORM\Entity(repositoryClass: VatSettingsRepository::class)]
#[ORM\Table(name: 'vat_settings')]
#[ORM\UniqueConstraint(name: 'uniq_vat_settings_dossier', columns: ['dossier_id'])]
class VatSettings implements DossierOwned
{
    use DossierOwnedTrait;

    public const string FULL_COEFFICIENT = '100.00';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: VatRegime::class)]
    private VatRegime $regime;

    #[ORM\Column]
    private bool $servicesOnDebits;

    /** In percent, two decimals, as an exact decimal text. */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    private string $deductionCoefficient;

    public function __construct(Dossier $dossier, VatRegime $regime = VatRegime::NormalMonthly, bool $servicesOnDebits = false, string $deductionCoefficient = self::FULL_COEFFICIENT)
    {
        $this->dossier = $dossier;
        $this->regime = $regime;
        $this->servicesOnDebits = $servicesOnDebits;
        $this->deductionCoefficient = $deductionCoefficient;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRegime(): VatRegime
    {
        return $this->regime;
    }

    public function isServicesOnDebits(): bool
    {
        return $this->servicesOnDebits;
    }

    public function getDeductionCoefficient(): string
    {
        return $this->deductionCoefficient;
    }

    public function describe(VatRegime $regime, bool $servicesOnDebits, string $deductionCoefficient): void
    {
        $this->regime = $regime;
        $this->servicesOnDebits = $servicesOnDebits;
        $this->deductionCoefficient = $deductionCoefficient;
    }
}
