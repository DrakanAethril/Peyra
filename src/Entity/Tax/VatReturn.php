<?php

declare(strict_types=1);

namespace App\Entity\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Enum\Tax\VatRegime;
use App\Enum\Tax\VatReturnState;
use App\Repository\Tax\VatReturnRepository;
use App\Service\Tax\Vat\VatPeriod;
use Doctrine\ORM\Mapping as ORM;

/**
 * The VAT return of a period (step 3.1a): what was declared, line by line, in whole euros - the form
 * computed from the books at level G, typed by the student at B, A and 0 -, kept as `values`
 * (line => {base, tax}); its totals are the form's own calculation. A period has one return.
 * « Préparée » is the state the simulated portal files (step 3.2, VatFiling); « Déposée » no longer changes.
 */
#[ORM\Entity(repositoryClass: VatReturnRepository::class)]
#[ORM\Table(name: 'vat_return')]
#[ORM\UniqueConstraint(name: 'uniq_vat_return_period', columns: ['dossier_id', 'period_start'])]
class VatReturn implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodStart;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodEnd;

    #[ORM\Column(length: 20, enumType: VatRegime::class)]
    private VatRegime $regime;

    #[ORM\Column(length: 20, enumType: VatReturnState::class)]
    private VatReturnState $state = VatReturnState::ToPrepare;

    /** @var array<string, array{base: ?int, tax: ?int}> */
    #[ORM\Column(type: 'json')]
    private array $declared = [];

    /** The dossier's date it was prepared on. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $preparedOn = null;

    /** A fingerprint of the validated entries the return was prepared from: the CA3 says when they changed since. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $booksBasis = null;

    public function __construct(Dossier $dossier, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd, VatRegime $regime)
    {
        $this->dossier = $dossier;
        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
        $this->regime = $regime;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPeriodStart(): \DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function getPeriodEnd(): \DateTimeImmutable
    {
        return $this->periodEnd;
    }

    public function period(): VatPeriod
    {
        return new VatPeriod($this->periodStart, $this->periodEnd);
    }

    public function getRegime(): VatRegime
    {
        return $this->regime;
    }

    public function getState(): VatReturnState
    {
        return $this->state;
    }

    /** @return array<string, array{base: ?int, tax: ?int}> */
    public function getDeclared(): array
    {
        return $this->declared;
    }

    public function getPreparedOn(): ?\DateTimeImmutable
    {
        return $this->preparedOn;
    }

    /** @param array<string, array{base: ?int, tax: ?int}> $declared */
    public function record(array $declared): void
    {
        $this->declared = $declared;
    }

    public function getBooksBasis(): ?string
    {
        return $this->booksBasis;
    }

    /** @param array<string, array{base: ?int, tax: ?int}> $declared */
    public function prepare(array $declared, \DateTimeImmutable $on, ?string $booksBasis = null): void
    {
        $this->declared = $declared;
        $this->booksBasis = $booksBasis;
        $this->state = VatReturnState::Prepared;
        $this->preparedOn = $on;
    }

    /** Filed on the simulated tax portal (step 3.2): the return no longer changes. */
    public function file(): void
    {
        if (VatReturnState::Prepared !== $this->state) {
            throw new \LogicException('Only a prepared return is filed.');
        }
        $this->state = VatReturnState::Filed;
    }
}
