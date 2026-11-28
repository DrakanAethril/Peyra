<?php

declare(strict_types=1);

namespace App\Entity\Finance;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Finance\InvestmentStudyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An investment study (Pilotage › Investissement, lot 5, step 5.5): its hypotheses only - the
 * tables are worked out again at each display (InvestmentStudyReader).
 *
 * - `project`: the cost excluding VAT and the years it is depreciated over (straight line), the
 *   resale value at the end and the working capital needed at the start (cents), the discount and
 *   income tax rates (decimal texts, %), and year by year the revenue and the cash charges (cents);
 * - `financing`: the loan (capital in cents, rate in %, years, LoanMode; no loan at a nil capital),
 *   the lease (rent a year in cents, years, purchase option; no lease at a nil rent), and for the
 *   financing plan the owners' contribution and the opening cash (cents);
 * - `answers`: at « Aucun filet », the figures the student typed, by cell, in cents or hundredths;
 * - `comment`: what the student writes about the tables.
 *
 * @phpstan-type Project array{amount: int, years: int, residual: int, workingCapital: int, discountRate: string, taxRate: string, revenues: list<int>, charges: list<int>}
 * @phpstan-type Financing array{loanCapital: int, loanRate: string, loanYears: int, loanMode: string, rent: int, leaseYears: int, option: int, contribution: int, openingCash: int}
 */
#[ORM\Entity(repositoryClass: InvestmentStudyRepository::class)]
#[ORM\Table(name: 'investment_study')]
class InvestmentStudy implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $label;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $project = [];

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $financing = [];

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers = [];

    #[ORM\Column(type: Types::TEXT)]
    private string $comment = '';

    public function __construct(Dossier $dossier, string $label)
    {
        $this->dossier = $dossier;
        $this->label = $label;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /** @return Project|null null until the project is saved */
    public function getProject(): ?array
    {
        if ([] === $this->project) {
            return null;
        }
        $p = $this->project;

        return [
            'amount' => self::int($p['amount'] ?? 0),
            'years' => self::int($p['years'] ?? 1),
            'residual' => self::int($p['residual'] ?? 0),
            'workingCapital' => self::int($p['workingCapital'] ?? 0),
            'discountRate' => self::string($p['discountRate'] ?? '0'),
            'taxRate' => self::string($p['taxRate'] ?? '0'),
            'revenues' => self::ints($p['revenues'] ?? []),
            'charges' => self::ints($p['charges'] ?? []),
        ];
    }

    /** @param Project $project */
    public function setProject(array $project): void
    {
        $this->project = $project;
    }

    /** @return Financing */
    public function getFinancing(): array
    {
        $f = $this->financing;

        return [
            'loanCapital' => self::int($f['loanCapital'] ?? 0),
            'loanRate' => self::string($f['loanRate'] ?? '0'),
            'loanYears' => self::int($f['loanYears'] ?? 0),
            'loanMode' => self::string($f['loanMode'] ?? 'annuity'),
            'rent' => self::int($f['rent'] ?? 0),
            'leaseYears' => self::int($f['leaseYears'] ?? 0),
            'option' => self::int($f['option'] ?? 0),
            'contribution' => self::int($f['contribution'] ?? 0),
            'openingCash' => self::int($f['openingCash'] ?? 0),
        ];
    }

    /** @param Financing $financing */
    public function setFinancing(array $financing): void
    {
        $this->financing = $financing;
    }

    /** @return array<string, int> */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    /** @param array<string, int> $answers */
    public function setAnswers(array $answers): void
    {
        $this->answers = $answers;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function describe(string $label, string $comment): void
    {
        $this->label = $label;
        $this->comment = $comment;
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : 0;
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : '0';
    }

    /** @return list<int> */
    private static function ints(mixed $values): array
    {
        return \is_array($values) ? array_values(array_map(self::int(...), $values)) : [];
    }
}
