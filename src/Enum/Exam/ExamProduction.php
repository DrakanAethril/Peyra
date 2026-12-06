<?php

declare(strict_types=1);

namespace App\Enum\Exam;

/**
 * The closed list of what a candidate's hand-in may gather (lot 6, step 6.1a; QUESTIONS 2026-12-06):
 * only what the dossier already prints as a PDF, plus the saved SQL queries. Neither the CA3 nor the
 * Pilotage tables: they have no PDF, they are shown on screen during the oral and read at the correction.
 */
enum ExamProduction: string
{
    case Journals = 'journals';
    case GeneralLedger = 'general_ledger';
    case TrialBalance = 'trial_balance';
    case ThirdPartyBalance = 'third_party_balance';
    case AgedBalance = 'aged_balance';
    case BankReconciliation = 'bank_reconciliation';
    case FinancialStatements = 'financial_statements';
    case Payslips = 'payslips';
    case PayrollRegister = 'payroll_register';
    case FixedAssets = 'fixed_assets';
    case SqlQueries = 'sql_queries';

    public function label(): string
    {
        return match ($this) {
            self::Journals => 'Journaux',
            self::GeneralLedger => 'Grand livre',
            self::TrialBalance => 'Balance générale',
            self::ThirdPartyBalance => 'Balance auxiliaire',
            self::AgedBalance => 'Balance âgée',
            self::BankReconciliation => 'État de rapprochement',
            self::FinancialStatements => 'États financiers (bilan et compte de résultat)',
            self::Payslips => 'Bulletins de paie du mois du dossier',
            self::PayrollRegister => 'Livre de paie',
            self::FixedAssets => 'Tableau des immobilisations',
            self::SqlQueries => 'Requêtes SQL enregistrées',
        };
    }

    /**
     * The productions named by their values, in the catalogue's order; an unknown value is dropped.
     *
     * @param list<string> $values
     *
     * @return list<self>
     */
    public static function fromValues(array $values): array
    {
        return array_values(array_filter(self::cases(), static fn (self $one): bool => \in_array($one->value, $values, true)));
    }
}
