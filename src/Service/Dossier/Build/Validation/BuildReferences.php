<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Entity\Payroll\CollectiveAgreement;
use App\Enum\Payroll\PayrollBodyKind;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Payroll\Plan\PayrollItemDraft;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * The snapshot BuildValidator reads besides the document (conception § 17.4.1), in primitives: the reference charts
 * (the accounts a dossier receives, padded to six digits, by date of effect), the millésimes of regulatory values
 * installed, the collective agreements of the catalogue with their levels, the activities of the référentiel, the
 * rubriques of the standard plan de paie, the roots of the telephone numbers reserved for fiction, the regulatory values
 * in force on a day (`regulatoryAt`, RegulatoryReader::at(): the VAT rates, the declining coefficients, the agreements'
 * clauses), the standard plan de paie as its file reads (`payrollPlan`) and the agreements themselves (`collectiveAgreements`,
 * by IDCC) the payroll's engine reads (family 6) - and the state of the construction: the chunks accepted (not rewound), in their order, and how many chunks it has received in all.
 * BuildReferencesReader builds it from the database and the files; a test builds it by hand.
 */
final readonly class BuildReferences
{
    /**
     * @param list<array{from: ?\DateTimeImmutable, accounts: list<string>}> $charts     the latest first
     * @param list<int>                                                      $millesimes
     * @param array<array-key, list<string>>                                 $agreements levels by IDCC (« 3222 »)
     * @param list<string>                                                   $activities « A1.2 »…
     * @param list<string>                                                   $payrollItems the codes of the standard plan
     * @param list<string>                                                   $phoneRoots six digits each, « 019900 »
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot               $regulatoryAt
     * @param list<BuildDocument>                                            $accepted
     * @param ?array{bodies: array<string, string>, items: list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>} $payrollPlan PayrollPlanFile::readStandard()
     * @param array<array-key, CollectiveAgreement>                          $collectiveAgreements by IDCC
     * @param ?BuildBase                                                     $base       the copy a prolonged construction starts from
     */
    public function __construct(
        public array $charts,
        public array $millesimes,
        public array $agreements,
        public array $activities,
        public array $payrollItems,
        public array $phoneRoots,
        public \Closure $regulatoryAt,
        public array $accepted = [],
        public int $received = 0,
        public ?array $payrollPlan = null,
        public array $collectiveAgreements = [],
        public ?BuildBase $base = null,
    ) {
    }

    /**
     * The same snapshot at another point of the construction.
     *
     * @param list<BuildDocument> $accepted
     */
    public function withConstruction(array $accepted, int $received): self
    {
        return new self($this->charts, $this->millesimes, $this->agreements, $this->activities, $this->payrollItems, $this->phoneRoots, $this->regulatoryAt, $accepted, $received, $this->payrollPlan, $this->collectiveAgreements, $this->base);
    }

    /** The same snapshot for a construction that prolongs a copy (conception § 17.5.7). */
    public function withBase(?BuildBase $base): self
    {
        return new self($this->charts, $this->millesimes, $this->agreements, $this->activities, $this->payrollItems, $this->phoneRoots, $this->regulatoryAt, $this->accepted, $this->received, $this->payrollPlan, $this->collectiveAgreements, $base);
    }

    /**
     * The accounts a dossier whose exercise starts that day receives from its reference chart.
     *
     * @return array<array-key, true>
     */
    public function accountsFor(\DateTimeImmutable $start): array
    {
        foreach ($this->charts as $chart) {
            if (null === $chart['from'] || $start->format('Y-m-d') >= $chart['from']->format('Y-m-d')) {
                return array_fill_keys($chart['accounts'], true);
            }
        }

        return [];
    }
}
