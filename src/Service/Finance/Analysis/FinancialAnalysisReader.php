<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Entity\Dossier\Dossier;
use App\Repository\Finance\FinancialAnalysisRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Shared\Money;

/**
 * Works out a dossier's financial analysis at each display (step 5.4a): the financial statements of
 * step 3.6 (the exercise of the dossier's date, drafts included, as the statements' screens show them
 * by default), the retreatments saved, then the pure ManagementAnalysis and FunctionalBalanceSheet.
 * The external staff and the lease payments left empty take what the books say (accounts 621 and 612)
 * - « retraitements proposés » - unless `propose` is false (« Aucun filet »: they are to type).
 * Runs in the dossier's context.
 */
final readonly class FinancialAnalysisReader
{
    public function __construct(
        private FinancialStatementsReader $statements,
        private FinancialAnalysisRepository $analyses,
    ) {
    }

    public function read(Dossier $dossier, bool $propose): FinancialAnalysisReading
    {
        $reading = $this->statements->read($dossier, EntryScope::WithDrafts);
        $saved = $this->analyses->findOf($dossier)?->getRetreatments() ?? [];
        if (!$reading->isAvailable()) {
            return new FinancialAnalysisReading($reading, $saved, Money::zero(), Money::zero(), Retreatments::none(), null, null);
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

        return new FinancialAnalysisReading(
            $reading,
            $saved,
            $staff,
            $lease,
            $retreatments,
            ManagementAnalysis::compute($figures, $retreatments),
            FunctionalBalanceSheet::compute($figures, $retreatments),
        );
    }
}
