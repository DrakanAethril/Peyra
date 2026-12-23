<?php

declare(strict_types=1);

namespace App\Tests\Service\Help;

use App\Service\Help\HelpLibrary;
use App\Service\Help\HelpTopics;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The « ? » of each screen (step 7.8): the table names routes that exist in the teacher space or, since
 * step 11.1, inside a dossier, and articles that exist; a screen the table does not name opens the
 * contents page. A screen of the accounting, bank, third parties, closing, assets, tax or payroll
 * modules is never left without its article: it is in the table, or it is no screen and named here.
 */
final class HelpTopicsTest extends KernelTestCase
{
    /** The modules whose every screen has its article (step 11.1). */
    private const array EXPLAINED = ['Accounting', 'Banking', 'ThirdParty', 'Closing', 'Assets', 'Tax', 'Payroll'];

    /** What their controllers answer to a GET without being a screen: files, printed states, fragments, searches. */
    private const array NO_SCREEN = [
        'app_accounting_account_search', 'app_accounting_accounts_export', 'app_accounting_brouillard_export',
        'app_accounting_consultation_export', 'app_accounting_consultation_peek', 'app_accounting_entries_export', 'app_accounting_guided_preview',
        'app_accounting_edition_aged_balance_export', 'app_accounting_edition_aged_balance_pdf',
        'app_accounting_edition_general_ledger_export', 'app_accounting_edition_general_ledger_pdf',
        'app_accounting_edition_journals_export', 'app_accounting_edition_journals_pdf',
        'app_accounting_edition_third_party_balance_export', 'app_accounting_edition_third_party_balance_pdf',
        'app_accounting_edition_trial_balance_export', 'app_accounting_edition_trial_balance_pdf',
        'app_assets_statement_export', 'app_assets_statement_pdf',
        'app_bank_reconciliation_pdf', 'app_bank_statement_export', 'app_payments_export',
        'app_closing_fec_download', 'app_closing_statements_export', 'app_closing_statements_pdf',
        'app_due_schedule_export', 'app_third_parties_export',
        'app_payroll_declarations_pdf', 'app_payroll_edition_pdf', 'app_payroll_employee_contract', 'app_payroll_employee_final_settlement',
        'app_payroll_employee_payslip_pdf', 'app_payroll_employee_work_certificate', 'app_payroll_employees_export', 'app_payroll_payslip_pdf',
        'app_payroll_payslips_export', 'app_payroll_register_pdf', 'app_social_portal_dpae_receipt_pdf', 'app_social_portal_filing_attestation', 'app_social_portal_filing_download', 'app_social_portal_filing_pdf',
    ];

    public function testTheTableNamesOnlyRealScreensAndRealArticles(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $slugs = array_map(static fn ($article): string => $article->slug, self::getContainer()->get(HelpLibrary::class)->all());

        foreach (HelpTopics::table() as $route => $slug) {
            $found = $router->getRouteCollection()->get($route);
            self::assertNotNull($found, $route.': no such route.');
            self::assertMatchesRegularExpression('#^/(teacher|d/\{dossier\})(/|$)#', $found->getPath(), $route.': not a screen of the teacher space nor of a dossier.');
            self::assertContains($slug, $slugs, $route.' names the article « '.$slug.' », which does not exist.');
        }
    }

    public function testEveryGetScreenOfTheTeacherSpaceHasAnArticleOrOpensTheContents(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $withArticle = [];
        $withoutArticle = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $methods = $route->getMethods();
            if (!str_starts_with($route->getPath(), '/teacher') || ([] !== $methods && !\in_array('GET', $methods, true)) || str_starts_with($name, 'app_help')) {
                continue;
            }
            if (null === HelpTopics::slugFor($name)) {
                $withoutArticle[] = $name;
            } else {
                $withArticle[] = $name;
            }
        }

        self::assertNotEmpty($withArticle);
        self::assertContains('app_library_colleagues', $withoutArticle, 'The colleague picker\'s data route is no screen: it opens the contents.');
        self::assertSame('parametres-reglementaires', HelpTopics::slugFor('app_regulatory'));
        self::assertSame('annees-scolaires', HelpTopics::slugFor('app_admin_years'));
        self::assertSame('bibliotheque-commune', HelpTopics::slugFor('app_library_shares'));
        self::assertSame('mission-sur-sage', HelpTopics::slugFor('app_mission_sage_matches'));
        self::assertSame('mission-sur-sage', HelpTopics::slugFor('app_mission_sage_batch'));
        self::assertNull(HelpTopics::slugFor(null));
        self::assertSame('distribuer', HelpTopics::slugFor('app_library_distribute'));
        self::assertSame('faire-passer-une-epreuve', HelpTopics::slugFor('app_exam_live'));
        self::assertSame('faire-passer-une-epreuve', HelpTopics::slugFor('app_teacher_class_exams'));
        self::assertSame('creer-un-dossier-avec-claude', HelpTopics::slugFor('app_library_new_claude'));
        self::assertSame('creer-un-dossier-avec-claude', HelpTopics::slugFor('app_library_build'));
    }

    public function testEveryScreenOfTheAccountingAndPayrollModulesOfADossierHasItsArticle(): void
    {
        $seen = [];
        $missing = [];
        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $methods = $route->getMethods();
            $controller = $route->getDefault('_controller');
            if (!str_starts_with($route->getPath(), '/d/{dossier}') || ([] !== $methods && !\in_array('GET', $methods, true)) || !\is_string($controller)
                || 1 !== preg_match('/^App\\\\Controller\\\\('.implode('|', self::EXPLAINED).')\\\\/', $controller)) {
                continue;
            }
            $seen[] = $name;
            if (null === HelpTopics::slugFor($name) && !\in_array($name, self::NO_SCREEN, true)) {
                $missing[] = $name;
            }
        }

        self::assertSame([], $missing, 'A screen of a dossier without its article: add it to HelpTopics, or to NO_SCREEN if it is no screen.');
        self::assertSame([], array_values(array_diff(self::NO_SCREEN, $seen)), 'Named as no screen, but no such route.');
        self::assertSame([], array_values(array_intersect(self::NO_SCREEN, array_keys(HelpTopics::table()))), 'Both an article and no screen.');
        self::assertSame('saisir-valider-corriger', HelpTopics::slugFor('app_accounting_brouillard'));
        self::assertSame('banque-et-lettrage', HelpTopics::slugFor('app_bank_reconciliation'));
        self::assertSame('processus-p1', HelpTopics::slugFor('app_sales_documents'));
        self::assertSame('processus-p2', HelpTopics::slugFor('app_closing_exercise'));
        self::assertSame('tva-debits-encaissements-etranger', HelpTopics::slugFor('app_tax_vat_ca3'));
        self::assertSame('processus-p4', HelpTopics::slugFor('app_payroll_employee_exit'));
        self::assertSame('la-paie-d-un-mois', HelpTopics::slugFor('app_payroll_payslip'));
        self::assertSame('conventions-collectives', HelpTopics::slugFor('app_payroll_agreement'));
        self::assertSame('la-facture-electronique', HelpTopics::slugFor('app_einvoices_issued'));
        self::assertNull(HelpTopics::slugFor('app_dossier_dashboard'));
    }
}
