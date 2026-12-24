<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Entity\Dossier\Dossier;
use App\Repository\Finance\FinancialAnalysisRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Works out a dossier's financial analysis at each display (steps 5.4a and 5.4b): the financial
 * statements of step 3.6 (the exercise of the dossier's date, drafts included, as the statements'
 * screens show them by default), the retreatments saved, then the pure ManagementAnalysis and
 * FunctionalBalanceSheet, the ratios, the funding and cash flow tables and the comparison with the
 * previous exercise. The external staff and the lease payments left empty take what the books say
 * (accounts 621 and 612) - « retraitements proposés » - unless `propose` is false (« Aucun filet »:
 * they are to type). The previous balance sheet is the previous exercise's when it has entries, else
 * the opening balance of the à-nouveaux journal. Runs in the dossier's context.
 */
final readonly class FinancialAnalysisReader
{
    public function __construct(
        private FinancialStatementsReader $statements,
        private FinancialAnalysisRepository $analyses,
        private RegulatoryReader $regulatory,
    ) {
    }

    public function read(Dossier $dossier, bool $propose): FinancialAnalysisReading
    {
        $reading = $this->statements->read($dossier, EntryScope::WithDrafts);
        $analysis = $this->analyses->findOf($dossier);
        $saved = $analysis?->getRetreatments() ?? [];
        $comments = $analysis?->getComments() ?? [];
        if (!$reading->isAvailable()) {
            return new FinancialAnalysisReading($reading, $saved, Money::zero(), Money::zero(), Retreatments::none(), null, null, comments: $comments);
        }
        $figures = StatementFigures::of($reading->report());
        $staff = $figures->accounts(['621']);
        $lease = $figures->accounts(['612']);
        $value = static fn (string $field, Money $proposed): Money => isset($saved[$field]) ? Money::cents($saved[$field]) : ($propose && \in_array($field, ['externalStaff', 'leasePayments'], true) ? $proposed : Money::zero());
        $retreatments = new Retreatments(
            $value('externalStaff', $staff),
            $value('leasePayments', $lease),
            $value('leaseDepreciation', Money::zero()),
            $value('leaseOrigin', Money::zero()),
            $value('leaseAccumulated', Money::zero()),
            $value('discountedBills', Money::zero()),
        );
        $management = ManagementAnalysis::compute($figures, $retreatments);
        $functional = FunctionalBalanceSheet::compute($figures, $retreatments);

        $previousExercise = $reading->previousExercise;
        $previous = null === $previousExercise ? null : StatementFigures::of($reading->report(), true);
        $opening = null === $previous ? $this->statements->opening($dossier, EntryScope::WithDrafts) : null;
        $before = $previous ?? (null === $opening ? null : StatementFigures::of($opening));
        $snapshot = $this->regulatory->of($dossier)->at($dossier->getDossierDate());
        $vat = $snapshot->has('fiscal.vat.rates') ? $snapshot->decimal('fiscal.vat.rates', 'normal') : null;
        $days = FinancialRatios::commercialDays($reading->exercise()->getStartsOn(), $reading->at());
        $ratios = FinancialRatios::compute($figures, $functional, $management->cafFromResult, $retreatments, $before, $previous?->lines('RA', 'RB'), $vat, $days);

        return new FinancialAnalysisReading(
            $reading,
            $saved,
            $staff,
            $lease,
            $retreatments,
            $management,
            $functional,
            $ratios,
            null === $previousExercise ? null : self::previousRatios(StatementFigures::of($reading->report(), true), $vat, FinancialRatios::commercialDays($previousExercise->getStartsOn(), $previousExercise->getEndsOn())),
            null === $before ? null : FundingTable::compute($figures, $before, $management->cafFromResult),
            null !== $previousExercise ? 'Exercice '.$previousExercise->getCode() : (null === $before ? null : 'Bilan d’ouverture'),
            null === $previous ? null : AnalysisComparison::compute(ManagementAnalysis::compute($figures, Retreatments::none()), ManagementAnalysis::compute($previous, Retreatments::none()), FunctionalBalanceSheet::compute($figures, Retreatments::none()), FunctionalBalanceSheet::compute($previous, Retreatments::none())),
            $comments,
        );
    }

    /** @return list<Ratio> the previous exercise's ratios, on its books (no retreatment is kept for it) */
    private static function previousRatios(StatementFigures $previous, ?BigDecimal $vat, int $days): array
    {
        return FinancialRatios::compute($previous, FunctionalBalanceSheet::compute($previous, Retreatments::none()), ManagementAnalysis::compute($previous, Retreatments::none())->cafFromResult, Retreatments::none(), null, null, $vat, $days);
    }
}
