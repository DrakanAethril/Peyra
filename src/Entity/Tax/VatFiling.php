<?php

declare(strict_types=1);

namespace App\Entity\Tax;

use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Tax\VatFilingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A VAT return the simulated tax portal accepted (step 3.2; design-ux.md § 4.6 step 4): the
 * acknowledgement's number, the dossier's date it was filed on, its deadline and whether it came
 * after it, what it declared - frozen, line by line in whole euros, so the acknowledgement keeps
 * saying it -, and the télépaiement of the VAT due once ordered. One per return; a rejected filing
 * leaves nothing. VatFilings is the one writer.
 */
#[ORM\Entity(repositoryClass: VatFilingRepository::class)]
#[ORM\Table(name: 'vat_filing')]
#[ORM\UniqueConstraint(name: 'uniq_vat_filing_return', columns: ['vat_return_id'])]
#[ORM\UniqueConstraint(name: 'uniq_vat_filing_number', columns: ['dossier_id', 'number'])]
class VatFiling implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private VatReturn $vatReturn;

    /** The acknowledgement's number, « CA3-2026-000001 ». */
    #[ORM\Column(length: 20)]
    private string $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $filedOn;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueOn;

    /** @var array<string, array{base: ?int, tax: ?int}> what was filed, line => whole euros, totals included */
    #[ORM\Column(type: Types::JSON)]
    private array $declared;

    /** The VAT due (line 28), in whole euros: what the télépaiement pays. */
    #[ORM\Column]
    private int $amountDue;

    /** The dossier's date the télépaiement was ordered on; null until then. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidOn = null;

    /** @param array<string, array{base: ?int, tax: ?int}> $declared */
    public function __construct(VatReturn $vatReturn, string $number, \DateTimeImmutable $filedOn, \DateTimeImmutable $dueOn, array $declared, int $amountDue)
    {
        $this->dossier = $vatReturn->getDossier();
        $this->vatReturn = $vatReturn;
        $this->number = $number;
        $this->filedOn = $filedOn;
        $this->dueOn = $dueOn;
        $this->declared = $declared;
        $this->amountDue = $amountDue;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getVatReturn(): VatReturn
    {
        return $this->vatReturn;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getFiledOn(): \DateTimeImmutable
    {
        return $this->filedOn;
    }

    public function getDueOn(): \DateTimeImmutable
    {
        return $this->dueOn;
    }

    /** Filed after its deadline: accepted, the company is at fault. */
    public function isLate(): bool
    {
        return $this->filedOn > $this->dueOn;
    }

    /** @return array<string, array{base: ?int, tax: ?int}> */
    public function getDeclared(): array
    {
        return $this->declared;
    }

    public function getAmountDue(): int
    {
        return $this->amountDue;
    }

    public function getPaidOn(): ?\DateTimeImmutable
    {
        return $this->paidOn;
    }

    public function isPaid(): bool
    {
        return null !== $this->paidOn;
    }

    public function pay(\DateTimeImmutable $on): void
    {
        if (null !== $this->paidOn || $this->amountDue <= 0) {
            throw new \LogicException('Nothing to pay on this filing.');
        }
        $this->paidOn = $on;
    }
}
