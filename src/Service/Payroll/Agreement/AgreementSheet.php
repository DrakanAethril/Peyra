<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Enum\Payroll\AgreementClauseType;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;

/**
 * What the fiche of a collective agreement shows on one day (conception § 16.1, step 9A.5): each clause of
 * the file in its order - the value in force that day (typed, through AgreementTerms), its label, date of
 * effect, source and reading date, and whether it was read and verified or is still « à vérifier » - and
 * the clauses the file carries that were not yet in force. Pure: the snapshot is the dossier's day.
 *
 * @phpstan-type SheetClause array{type: AgreementClauseType, key: string, label: string, effectiveFrom: \DateTimeImmutable, sourceUrl: string|null, consultedOn: \DateTimeImmutable|null, verified: bool, note: string|null, clause: object}
 */
final readonly class AgreementSheet
{
    /**
     * @param list<SheetClause>          $clauses in force on the day, in the file's order
     * @param list<AgreementClauseType>  $notInForce
     */
    private function __construct(
        public CollectiveAgreement $agreement,
        public AgreementTerms $terms,
        public array $clauses,
        public array $notInForce,
        /** What a meal is worth that day, under an agreement that has the clause (1979). */
        public ?Money $mealValue = null,
    ) {
    }

    /** @throws \App\Service\Regulatory\MissingRegulatoryValue when a clause in force does not hold its form */
    public static function of(CollectiveAgreement $agreement, RegulatorySnapshot $snapshot): self
    {
        $terms = AgreementTerms::at($agreement, $snapshot);
        $clauses = [];
        $notInForce = [];
        foreach ($agreement->getClauses() as $key => $type) {
            $clause = $terms->clauseOf($type);
            if (null === $clause || !$snapshot->has($key)) {
                $notInForce[] = $type;
                continue;
            }
            $value = $snapshot->value($key);
            $clauses[] = [
                'type' => $type,
                'key' => $key,
                'label' => $value->getLabel(),
                'effectiveFrom' => $value->getEffectiveFrom(),
                'sourceUrl' => $value->getSourceUrl(),
                'consultedOn' => $value->getConsultedOn(),
                'verified' => $value->isVerified(),
                'note' => $value->getNote(),
                'clause' => $clause,
            ];
        }

        return new self($agreement, $terms, $clauses, array_values(array_unique($notInForce, \SORT_REGULAR)), $terms->mealBenefit()?->mealValue($snapshot));
    }

    /** The label of a category, « — » when the code is not one of the agreement's. */
    public function categoryLabel(string $code): string
    {
        foreach ($this->agreement->getCategories() as $category) {
            if ($category->code === $code) {
                return $category->label;
            }
        }

        return '—';
    }
}
