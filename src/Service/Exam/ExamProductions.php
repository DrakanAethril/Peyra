<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamSession;
use App\Enum\Exam\ExamProduction;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Payslip\PayslipBook;

/**
 * The productions a session expects, read in a candidate's dossier (lot 6, step 6.1e): for each one the
 * PDFs the dossier already makes (the route and its default window, a payslip or a reconciliation per
 * line it holds) or the saved SQL queries. The « Productions à imprimer » page lists them and the hand-in
 * gathers them; neither computes anything the dossier's own screens do not.
 */
final readonly class ExamProductions
{
    public function __construct(
        private DossierContext $context,
        private PayslipBook $payslips,
        private BankStatementRepository $statements,
        private SqlQueryRepository $queries,
    ) {
    }

    /** @return list<ExamProductionGroup> in the catalogue's order */
    public function of(ExamSession $session, Dossier $dossier): array
    {
        $key = ['dossier' => (int) $dossier->getId()];
        $groups = [];
        foreach ($session->getProductions() as $production) {
            $groups[] = match ($production) {
                ExamProduction::Journals => self::single($production, 'app_accounting_edition_journals_pdf', $key),
                ExamProduction::GeneralLedger => self::single($production, 'app_accounting_edition_general_ledger_pdf', $key),
                ExamProduction::TrialBalance => self::single($production, 'app_accounting_edition_trial_balance_pdf', $key),
                ExamProduction::ThirdPartyBalance => self::single($production, 'app_accounting_edition_third_party_balance_pdf', $key),
                ExamProduction::AgedBalance => new ExamProductionGroup($production, [
                    new ExamProductionLink('Balance âgée · clients', 'app_accounting_edition_aged_balance_pdf', $key),
                    new ExamProductionLink('Balance âgée · fournisseurs', 'app_accounting_edition_aged_balance_pdf', $key + ['kind' => ThirdPartyKind::Supplier->value]),
                ]),
                ExamProduction::BankReconciliation => new ExamProductionGroup($production, $this->reconciliations($dossier, $key)),
                ExamProduction::FinancialStatements => self::single($production, 'app_closing_statements_pdf', $key),
                ExamProduction::Payslips => new ExamProductionGroup($production, $this->payslipLinks($dossier, $key)),
                ExamProduction::PayrollRegister => self::single($production, 'app_payroll_edition_pdf', $key + ['view' => 'book']),
                ExamProduction::FixedAssets => self::single($production, 'app_assets_statement_pdf', $key),
                ExamProduction::SqlQueries => new ExamProductionGroup($production, [], $this->context->within($dossier, fn (): array => $this->queries->findAllByTitle())),
            };
        }

        return $groups;
    }

    /** @param array<string, string|int> $parameters */
    private static function single(ExamProduction $production, string $route, array $parameters): ExamProductionGroup
    {
        return new ExamProductionGroup($production, [new ExamProductionLink($production->label(), $route, $parameters)]);
    }

    /**
     * @param array<string, string|int> $key
     *
     * @return list<ExamProductionLink>
     */
    private function reconciliations(Dossier $dossier, array $key): array
    {
        // Journal and employee are lazy associations: they are read inside the context, never after it.
        return $this->context->within($dossier, function () use ($dossier, $key): array {
            $links = [];
            foreach ($this->statements->findLatestFirst($dossier) as $statement) {
                if ($statement->isReconciled()) {
                    $links[] = new ExamProductionLink(\sprintf('État de rapprochement · %s n° %d', $statement->getJournal()->getLabel(), $statement->getNumber()), 'app_bank_reconciliation_pdf', $key + ['id' => (int) $statement->getId()]);
                }
            }

            return $links;
        });
    }

    /**
     * @param array<string, string|int> $key
     *
     * @return list<ExamProductionLink>
     */
    private function payslipLinks(Dossier $dossier, array $key): array
    {
        return $this->context->within($dossier, function () use ($dossier, $key): array {
            $links = [];
            foreach ($this->payslips->payslipsOf($dossier, $this->payslips->month($dossier)) as $payslip) {
                if ($payslip->isValidated()) {
                    $employee = $payslip->getEmployee();
                    $links[] = new ExamProductionLink('Bulletin de paie · '.$employee->getFullName(), 'app_payroll_payslip_pdf', $key + ['number' => $employee->getRegistrationNumber()]);
                }
            }

            return $links;
        });
    }
}
