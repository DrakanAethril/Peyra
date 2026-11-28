<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Accounting\EntryLine;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\AnalyticAllocationRepository;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The share of an entry line on a section (lot 5, step 5.1): its rate in percent, an exact decimal,
 * and the amount it makes, on the line's side (a debit line's shares are debits). The general entry
 * is never touched: this is data attached to its line, written by the Ledger with the line
 * (EntryLine::ledgerAllocate()) and frozen with it once the entry is validated (LedgerGuard).
 */
#[ORM\Entity(repositoryClass: AnalyticAllocationRepository::class)]
#[ORM\Table(name: 'analytic_allocation')]
#[ORM\Index(name: 'idx_analytic_allocation_section', columns: ['section_id'])]
class AnalyticAllocation implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'allocations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EntryLine $line;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private AnalyticSection $section;

    /** « 80.0000 »: percent of the line, 0 excluded, 100 at most. */
    #[ORM\Column(type: Types::DECIMAL, precision: 7, scale: 4)]
    private string $rate;

    #[ORM\Column(type: 'money')]
    private Money $amount;

    public function __construct(EntryLine $line, AnalyticSection $section, BigDecimal $rate, Money $amount)
    {
        $this->dossier = $line->getDossier();
        $this->line = $line;
        $this->section = $section;
        $this->rate = (string) $rate->toScale(4);
        $this->amount = $amount;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLine(): EntryLine
    {
        return $this->line;
    }

    public function getSection(): AnalyticSection
    {
        return $this->section;
    }

    public function getRate(): BigDecimal
    {
        return BigDecimal::of($this->rate);
    }

    public function getAmount(): Money
    {
        return $this->amount;
    }
}
