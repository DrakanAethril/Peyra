<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\JournalType;
use App\Enum\Analytics\CostCentreRole;
use App\Enum\Assets\DepreciationMethod;
use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\LegalForm;
use App\Enum\Dossier\ProfitTaxRegime;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Dossier\VatRegime;
use App\Enum\Inventory\StockValuationMethod;
use App\Enum\Mission\MissionModule;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\HeadcountCondition;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollBodyKind;
use App\Enum\Payroll\PayrollCeiling;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Enum\Payroll\PayrollStatusCondition;
use App\Enum\Payroll\PayslipLine;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Enum\Payroll\SalaryCondition;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\SickLeaveNature;
use App\Enum\Payroll\WorkingTime;
use App\Enum\Shared\BtsProcess;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\PaymentTermKind;
use App\Service\Finance\Investment\LoanMode;

/**
 * The shape of `peyra-dossier/1` (conception § 17.3): every key of every chunk, of every nature of operation and of every
 * gesture, with what it holds. It is the format's single declaration: FormatReader reads a document against it, and
 * DossierFormatCatalog's key lines are held to `paths()` by a test, both ways - a key added here and not documented, or
 * documented and not read, fails it. A key that is optional now may stay so; a new required key, a key that changes
 * meaning or a nature withdrawn makes `peyra-dossier/2`.
 */
final class BuildFormat
{
    public const string FORMAT = 'peyra-dossier';
    public const int VERSION = 1;
    /** The largest document a chunk may be, in bytes of JSON (conception § 17.7.7). */
    public const int MAX_BYTES = 1_048_576;
    /** The longest period of a chunk `operations` or `paie`, in months. */
    public const int MAX_PERIOD_MONTHS = 3;

    /** The keys of a chunk the reader itself reads, before its shape: they are the format's own, part « principes ». */
    public const array ENVELOPE = ['format', 'chunk', 'notes'];

    private const string CODE_KEY = '/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,19}$/';

    public static function current(): string
    {
        return self::FORMAT.'/'.self::VERSION;
    }

    /** The shape of a chunk, its envelope (`format`, `chunk`) left out, `notes` in. */
    public static function chunk(BuildChunkKind $kind): FormatNode
    {
        $notes = ['notes?' => FormatNode::text(2000)];

        return match ($kind) {
            BuildChunkKind::Company => FormatNode::object($notes + self::company()),
            BuildChunkKind::Opening => FormatNode::object($notes + self::opening()),
            BuildChunkKind::Scenario => FormatNode::object($notes + self::scenario()),
            BuildChunkKind::Operations => FormatNode::object($notes + [
                'period' => self::period(),
                'operations' => FormatNode::list(self::operation(), 300),
            ]),
            BuildChunkKind::Payroll => FormatNode::object($notes + [
                'period' => self::period(),
                'hires?' => FormatNode::list(self::employee(), 10),
                'terms?' => FormatNode::list(self::terms(), 40),
                'exits?' => FormatNode::list(self::exit(), 10),
                'months' => FormatNode::list(self::payrollMonth(), self::MAX_PERIOD_MONTHS),
            ]),
            BuildChunkKind::Missions => FormatNode::object($notes + [
                'missions' => FormatNode::list(self::mission(), 12),
            ]),
        };
    }

    /** One mission, in a chunk `missions` or alone (the connector's `mission_create`, conception § 17.13.2). */
    public static function mission(): FormatNode
    {
        return FormatNode::object([
            'key' => FormatNode::code(10),
            'title' => FormatNode::text(120),
            'statement' => FormatNode::text(4000),
            'date' => FormatNode::date(),
            'due_days' => FormatNode::integer(1, 60),
            'level' => FormatNode::choice(AssistanceLevel::class),
            'behaviour' => FormatNode::choice(AccountingBehaviour::class),
            'modules' => FormatNode::list(FormatNode::choice(MissionModule::class), 9),
            'activities' => FormatNode::list(FormatNode::code(10), 20),
            'tasks' => FormatNode::list(FormatNode::object([
                'key' => FormatNode::code(20),
                'title' => FormatNode::text(120),
                'instruction' => FormatNode::text(1000),
                'check' => FormatNode::choice(['declared', 'pieces', 'drafts', 'statements', 'query']),
            ]), 20),
            'pieces?' => FormatNode::list(FormatNode::object([
                'supplier' => FormatNode::code(),
                'number' => FormatNode::text(40),
                'date' => FormatNode::date(),
                'due?' => FormatNode::date(),
                'order?' => FormatNode::text(40),
                'lines' => FormatNode::list(FormatNode::object([
                    'designation' => FormatNode::text(120),
                    'unit?' => FormatNode::text(10),
                    'quantity' => FormatNode::quantity(),
                    'price' => FormatNode::signedAmount(),
                    'rate' => FormatNode::rate(),
                ]), 6),
                'errors?' => FormatNode::list(FormatNode::object([
                    'target' => FormatNode::text(40),
                    'place' => FormatNode::choice(['reading', 'proposal', 'both']),
                    'wrong' => FormatNode::text(40),
                ]), 6),
                'faults?' => FormatNode::list(FormatNode::choice(['duplicate']), 1),
            ]), 20),
            'setup?' => FormatNode::list(self::gesture(), 30),
            'answer' => FormatNode::list(self::gesture(), 30),
        ])->named('mission', CatalogPart::Missions);
    }

    /**
     * Every key path the catalogue's part documents, with its node: `company.siren`, `third_parties[].terms.kind`,
     * `purchase.lines[].price`. A list's item is `[]`, a table's key its label (`elements.<matricule>`); a named node
     * is a path of its own where it is used, and its keys are documented under its name in its own part.
     *
     * @return array<string, FormatNode>
     */
    public static function paths(CatalogPart $part): array
    {
        return self::walk($part)[0];
    }

    /**
     * The paths of `paths()` whose key a document may leave out (« facultatif » in the catalogue).
     *
     * @return list<string>
     */
    public static function optionalPaths(CatalogPart $part): array
    {
        return self::walk($part)[1];
    }

    /** @return array{array<string, FormatNode>, list<string>} */
    private static function walk(CatalogPart $part): array
    {
        $paths = [];
        $optional = [];
        if (CatalogPart::Principles === $part) {
            return [['format' => FormatNode::text(), 'chunk' => FormatNode::choice(BuildChunkKind::class), 'notes' => FormatNode::text(2000)], ['notes']];
        }
        $chunk = BuildChunkKind::tryFrom($part->value);
        if (null !== $chunk) {
            $node = self::chunk($chunk);
            $fields = $node->fields;
            unset($fields['notes']);
            self::fields($fields, $node->required, '', $paths, $optional);
        }
        foreach (self::named() as $node) {
            if ($node->part === $part) {
                self::flattenNamed($node, $paths, $optional);
            }
        }

        return [$paths, $optional];
    }

    /** @return array<string, FormatNode> every named node reached from the chunks, by name */
    public static function named(): array
    {
        $found = [];
        foreach (BuildChunkKind::cases() as $kind) {
            self::collect(self::chunk($kind), $found);
        }

        return $found;
    }

    /** @return array<string, FormatNode> */
    private static function company(): array
    {
        return [
            'company' => FormatNode::object([
                'denomination' => FormatNode::text(120),
                'legal_form' => FormatNode::choice(LegalForm::class),
                'capital' => FormatNode::amount(),
                'siren' => FormatNode::code(9),
                'nic' => FormatNode::code(5),
                'naf_code?' => FormatNode::code(6),
                'activity' => FormatNode::text(1000),
                'street' => FormatNode::text(120),
                'street2?' => FormatNode::text(120),
                'postal_code' => FormatNode::code(5),
                'city' => FormatNode::text(80),
                'rcs_city?' => FormatNode::text(80),
                'iban?' => FormatNode::code(34),
                'vat_regime' => FormatNode::choice(VatRegime::class),
                'profit_tax_regime' => FormatNode::choice(ProfitTaxRegime::class),
            ], [
                'siret' => 'Peyra compose le SIRET du SIREN et du NIC.',
            ]),
            'library' => FormatNode::object([
                'title' => FormatNode::text(120),
                'description' => FormatNode::text(2000),
                'level' => FormatNode::choice(TemplateLevel::class),
                'processes' => FormatNode::list(FormatNode::choice(BtsProcess::class), 7),
            ]),
            'exercises' => FormatNode::list(FormatNode::object([
                'code' => FormatNode::code(10),
                'start' => FormatNode::date(),
                'end' => FormatNode::date(),
                'closed' => FormatNode::boolean(),
            ]), 2),
            'dossier_date' => FormatNode::date(),
            'chart?' => FormatNode::list(FormatNode::object([
                'number' => FormatNode::account(),
                'label' => FormatNode::text(120),
            ]), 300),
            'journals' => FormatNode::list(FormatNode::object([
                'code' => FormatNode::code(6),
                'label' => FormatNode::text(60),
                'type' => FormatNode::choice(JournalType::class),
                'counterpart?' => FormatNode::account(),
            ]), 20),
            'banks' => FormatNode::list(FormatNode::object([
                'account' => FormatNode::account(),
                'journal' => FormatNode::code(6),
                'iban?' => FormatNode::code(34),
                'overdraft?' => FormatNode::amount(),
            ]), 6),
            'analytics?' => FormatNode::object([
                'axes' => FormatNode::list(FormatNode::object([
                    'code' => FormatNode::code(),
                    'label' => FormatNode::text(80),
                    'sections' => FormatNode::list(FormatNode::object([
                        'code' => FormatNode::code(),
                        'label' => FormatNode::text(80),
                    ]), 30),
                ]), 4),
                'keys?' => FormatNode::list(FormatNode::object([
                    'code' => FormatNode::code(),
                    'label' => FormatNode::text(80),
                    'spec' => FormatNode::text(300),
                ]), 20),
                'accounts?' => FormatNode::list(FormatNode::object([
                    'account' => FormatNode::account(),
                    'spec?' => FormatNode::text(300),
                    'non_incorporable?' => FormatNode::boolean(),
                ]), 200),
            ]),
            'third_parties' => FormatNode::list(FormatNode::object([
                'code' => FormatNode::code(),
                'kind' => FormatNode::choice(['customer', 'supplier', 'other']),
                'name' => FormatNode::text(120),
                'account?' => FormatNode::account(),
                'auxiliary?' => FormatNode::code(12),
                'individual?' => FormatNode::boolean(),
                'siren?' => FormatNode::code(9),
                'vat?' => FormatNode::code(20),
                'street?' => FormatNode::text(120),
                'street2?' => FormatNode::text(120),
                'postal_code?' => FormatNode::code(10),
                'city?' => FormatNode::text(80),
                'country?' => FormatNode::code(2),
                'contact?' => FormatNode::text(80),
                'email?' => FormatNode::text(120),
                'phone?' => FormatNode::text(20),
                'terms?' => FormatNode::object([
                    'kind' => FormatNode::choice(PaymentTermKind::class),
                    'days?' => FormatNode::integer(0, 120),
                    'day?' => FormatNode::integer(1, 31),
                ]),
                'method?' => FormatNode::choice(PaymentMethod::class),
                'note?' => FormatNode::text(500),
            ]), 300),
            'articles?' => FormatNode::list(FormatNode::object([
                'code' => FormatNode::code(),
                'designation' => FormatNode::text(120),
                'unit' => FormatNode::text(10),
                'price?' => FormatNode::amount(),
                'purchase_price?' => FormatNode::amount(),
                'rate?' => FormatNode::rate(),
                'account?' => FormatNode::account(),
                'stock' => FormatNode::boolean(),
                'method?' => FormatNode::choice(StockValuationMethod::class),
                'minimum?' => FormatNode::quantity(),
            ]), 500),
        ];
    }

    /** @return array<string, FormatNode> */
    private static function opening(): array
    {
        $line = static fn (array $refused): FormatNode => FormatNode::object([
            'account' => FormatNode::account($refused),
            'label?' => FormatNode::text(120),
            'debit?' => FormatNode::amount(),
            'credit?' => FormatNode::amount(),
        ]);

        return [
            'previous_exercise' => FormatNode::object([
                'income_statement' => FormatNode::list($line([]), 200),
                'taxable_result?' => FormatNode::signedAmount(),
            ]),
            'fixed_assets?' => FormatNode::list(FormatNode::object([
                'code' => FormatNode::code(10),
                'label' => FormatNode::text(120),
                'account' => FormatNode::account(),
                'depreciation_account?' => FormatNode::account(),
                'acquired_on' => FormatNode::date(),
                'in_service_on' => FormatNode::date(),
                'price' => FormatNode::amount(),
                'incidental_costs?' => FormatNode::amount(),
                'method' => FormatNode::choice(DepreciationMethod::class),
                'years?' => FormatNode::integer(1, 50),
                'fiscal_declining?' => FormatNode::boolean(),
                'supplier?' => FormatNode::code(),
                'components?' => FormatNode::list(FormatNode::object([
                    'label' => FormatNode::text(120),
                    'cost' => FormatNode::amount(),
                    'years' => FormatNode::integer(1, 50),
                ]), 10),
            ]), 60),
            'loans?' => FormatNode::list(self::loan(), 10),
            'stock?' => FormatNode::list(FormatNode::object([
                'article' => FormatNode::code(),
                'account?' => FormatNode::account(),
                'quantity' => FormatNode::quantity(),
                'unit_cost' => FormatNode::amount(),
                'impairment_rate?' => FormatNode::rate(),
            ]), 500),
            'open_invoices?' => FormatNode::list(FormatNode::object([
                'third_party' => FormatNode::code(),
                'number' => FormatNode::text(40),
                'date' => FormatNode::date(),
                'due' => FormatNode::date(),
                'amount' => FormatNode::amount(),
            ]), 300),
            'subscriptions?' => FormatNode::list(FormatNode::object([
                'label' => FormatNode::text(120),
                'supplier' => FormatNode::code(),
                'account' => FormatNode::account(),
                'amount' => FormatNode::amount(),
                'rate' => FormatNode::rate(),
                'day' => FormatNode::integer(1, 31),
                'first_month' => FormatNode::month(),
                'occurrences' => FormatNode::integer(1, 120),
                'pattern' => FormatNode::text(40),
            ]), 20),
            'payroll?' => FormatNode::object([
                'agreement?' => FormatNode::code(10),
                'establishment' => FormatNode::object([
                    'headcount' => FormatNode::quantity(),
                    'work_accident_rate' => FormatNode::rate(),
                    'mobility_rate?' => FormatNode::rate(),
                    'monthly_hours' => FormatNode::quantity(),
                ]),
                'bodies' => FormatNode::list(FormatNode::object([
                    'kind' => FormatNode::choice(PayrollBodyKind::class),
                    'name' => FormatNode::text(120),
                    'reference' => FormatNode::text(40),
                    'account?' => FormatNode::account(),
                ]), 8),
                'items?' => FormatNode::list(self::payrollItem(), 30),
            ]),
            'employees?' => FormatNode::list(self::employee(), 40),
            'payroll_months?' => FormatNode::list(self::payrollMonth(), 12),
            'opening' => FormatNode::object([
                'lines' => FormatNode::list(FormatNode::object([
                    'account' => FormatNode::account(ComputedByPeyra::OPENING_ROOTS),
                    'third_party?' => FormatNode::code(),
                    'label?' => FormatNode::text(120),
                    'debit?' => FormatNode::amount(),
                    'credit?' => FormatNode::amount(),
                    'due?' => FormatNode::date(),
                    'rate?' => FormatNode::rate(),
                ]), 300),
                'balancing_account' => FormatNode::account(),
            ]),
        ];
    }

    /** @return array<string, FormatNode> */
    private static function scenario(): array
    {
        $payment = static fn (): FormatNode => FormatNode::object([
            'bank' => FormatNode::account(),
            'day' => FormatNode::integer(1, 31),
        ]);

        return [
            'dossier_date?' => FormatNode::date(),
            'story' => FormatNode::text(4000),
            'targets' => FormatNode::list(FormatNode::object([
                'month' => FormatNode::month(),
                'revenue' => FormatNode::amount(),
                'purchases' => FormatNode::amount(),
                'payroll?' => FormatNode::amount(),
                'cash?' => FormatNode::list(FormatNode::object([
                    'bank' => FormatNode::account(),
                    'amount' => FormatNode::signedAmount(),
                ]), 6),
            ]), 24),
            'events?' => FormatNode::list(FormatNode::object([
                'date' => FormatNode::date(),
                'label' => FormatNode::text(200),
            ]), 50),
            'expected_ratios?' => FormatNode::list(FormatNode::object([
                'ratio' => FormatNode::choice(['gross_margin_rate', 'payroll_share', 'purchases_share', 'customer_days', 'supplier_days', 'stock_days']),
                'min' => FormatNode::quantity(),
                'max' => FormatNode::quantity(),
            ]), 10),
            'result_target?' => FormatNode::signedAmount(),
            'settings' => FormatNode::object([
                'vat?' => $payment(),
                'salaries?' => $payment(),
                'contributions?' => $payment(),
                'corporate_tax?' => FormatNode::object(['bank' => FormatNode::account()]),
                'clearing_days?' => FormatNode::integer(0, 15),
            ]),
            'end_state?' => FormatNode::object([
                'brouillard_from?' => FormatNode::date(),
                'vat_left?' => FormatNode::list(FormatNode::month(), 3),
                'unreconciled_from?' => FormatNode::date(),
            ]),
        ];
    }

    private static function period(): FormatNode
    {
        return FormatNode::object(['from' => FormatNode::date(), 'to' => FormatNode::date()]);
    }

    /** A loan of the opening, as a prolonged construction's base keeps it (BuildBase). */
    public static function loan(): FormatNode
    {
        return FormatNode::object([
            'code' => FormatNode::code(10),
            'label' => FormatNode::text(120),
            'account?' => FormatNode::account(),
            'bank' => FormatNode::account(),
            'capital' => FormatNode::amount(),
            'rate' => FormatNode::rate(),
            'months' => FormatNode::integer(1, 360),
            'mode?' => FormatNode::choice(LoanMode::class),
            'released_on' => FormatNode::date(),
            'first_due_on' => FormatNode::date(),
            'insurance?' => FormatNode::amount(),
        ]);
    }

    /** One employee, as `fixtures/demo/employees.yaml` writes them (DemoEmployeeFile). */
    private static function employee(): FormatNode
    {
        return FormatNode::object([
            'number' => FormatNode::code(10),
            'last_name' => FormatNode::text(60),
            'first_name' => FormatNode::text(60),
            'sex' => FormatNode::choice(Sex::class),
            'birth_date' => FormatNode::date(),
            'birth_place?' => FormatNode::text(80),
            'nationality?' => FormatNode::text(40),
            'nir' => FormatNode::code(15),
            'street' => FormatNode::text(120),
            'postal_code' => FormatNode::code(10),
            'city' => FormatNode::text(80),
            'withholding_rate' => FormatNode::rate(),
            'contract' => FormatNode::object([
                'type' => FormatNode::choice(ContractType::class),
                'hired_on' => FormatNode::date(),
                'hire_time?' => FormatNode::text(5),
                'trial?' => FormatNode::text(40),
                'ends_on?' => FormatNode::date(),
                'initial_term?' => FormatNode::date(),
                'reason?' => FormatNode::text(200),
                'seasonal?' => FormatNode::boolean(),
                'season_months_before?' => FormatNode::code(3),
                'diploma?' => FormatNode::text(120),
                'training_centre?' => FormatNode::text(120),
            ]),
            'terms' => FormatNode::list(FormatNode::object([
                'from' => FormatNode::date(),
                'job' => FormatNode::text(80),
                'classification?' => FormatNode::text(120),
                'level?' => FormatNode::code(20),
                'modality?' => FormatNode::text(16),
                'forfait_days?' => FormatNode::code(3),
                'status' => FormatNode::choice(['non_executive', 'executive']),
                'time' => FormatNode::choice(WorkingTime::class),
                'hours?' => FormatNode::quantity(),
                'salary' => FormatNode::amount(),
            ]), 12),
        ])->named('salarie', CatalogPart::Opening);
    }

    /** A later row of an employee's conditions (DemoPayrollMissionFile's `terms`). */
    private static function terms(): FormatNode
    {
        return FormatNode::object([
            'number' => FormatNode::code(10),
            'from' => FormatNode::date(),
            'salary' => FormatNode::amount(),
            'level?' => FormatNode::code(20),
        ])->named('conditions', CatalogPart::Payroll);
    }

    /** An end of contract, as the « Fin de contrat » tab takes it (DemoPayrollMissionFile's `exit`). */
    private static function exit(): FormatNode
    {
        return FormatNode::object([
            'number' => FormatNode::code(10),
            'reason' => FormatNode::choice(ExitReason::class),
            'notified_on?' => FormatNode::date(),
            'exit_on' => FormatNode::date(),
            'ground?' => FormatNode::choice(ExitGround::class),
            'notice_waived_from?' => FormatNode::date(),
            'pension_entitled?' => FormatNode::boolean(),
        ])->named('sortie', CatalogPart::Payroll);
    }

    /** A month of pay: the « Éléments du mois » card of each payslip, by registration number. */
    /** A rubrique of the dossier's own, beside the standard plan: the shape of `fixtures/demo/payroll.yaml`'s items. */
    private static function payrollItem(): FormatNode
    {
        $side = FormatNode::object([
            'source' => FormatNode::choice(PayrollRateSource::class),
            'key?' => FormatNode::text(80),
            'path?' => FormatNode::text(40),
            'value?' => FormatNode::quantity(),
        ]);

        return FormatNode::object([
            'code' => FormatNode::code(4),
            'label' => FormatNode::text(80),
            'kind' => FormatNode::choice(PayrollItemKind::class),
            'order?' => FormatNode::integer(1, 9999),
            'subtracts?' => FormatNode::boolean(),
            'benefit_in_kind?' => FormatNode::boolean(),
            'base' => FormatNode::choice(PayrollBase::class),
            'ceiling?' => FormatNode::choice(PayrollCeiling::class),
            'employee?' => $side,
            'employer?' => $side,
            'status?' => FormatNode::choice(PayrollStatusCondition::class),
            'headcount?' => FormatNode::choice(HeadcountCondition::class),
            'salary?' => FormatNode::choice(SalaryCondition::class),
            'body?' => FormatNode::choice(PayrollBodyKind::class),
            'line?' => FormatNode::choice(PayslipLine::class),
            'account?' => FormatNode::account(),
        ]);
    }

    private static function payrollMonth(): FormatNode
    {
        return FormatNode::object([
            'month' => FormatNode::month(),
            'elements' => FormatNode::map('<matricule>', self::CODE_KEY, self::card(), 40),
            'propose?' => FormatNode::list(FormatNode::code(10), 40),
        ])->named('mois_de_paie', CatalogPart::Payroll);
    }

    private static function card(): FormatNode
    {
        $rubrique = '/^[A-Za-z0-9]{1,10}$/';
        $leave = static fn (): FormatNode => FormatNode::object([
            'hours' => FormatNode::quantity(),
            'days_taken' => FormatNode::quantity(),
            'days_acquired' => FormatNode::quantity(),
            'reference_gross' => FormatNode::amount(),
        ]);

        return FormatNode::object([
            'quantity?' => FormatNode::map('<rubrique>', $rubrique, FormatNode::quantity(), 30),
            'amount?' => FormatNode::map('<rubrique>', $rubrique, FormatNode::signedAmount(), 30),
            'rate?' => FormatNode::map('<rubrique>', $rubrique, FormatNode::rate(), 30),
            'paid_leave?' => $leave(),
            'compensatory_leave?' => $leave(),
            'severance?' => FormatNode::object([
                'reference_salary' => FormatNode::amount(),
                'conventional_reference?' => FormatNode::amount(),
                'agreed?' => FormatNode::amount(),
                'previous_year_gross?' => FormatNode::amount(),
            ]),
            'unpaid_days?' => FormatNode::quantity(),
            'sick_leave?' => FormatNode::object(['from' => FormatNode::date(), 'to' => FormatNode::date(), 'nature?' => FormatNode::choice(SickLeaveNature::class)]),
            'public_holidays?' => FormatNode::map('<date>', '/^\d{4}-\d{2}-\d{2}$/', FormatNode::choice(PublicHolidayEntry::class), 11),
            'removed?' => FormatNode::list(FormatNode::code(10), 20),
            'intended_fault?' => FormatNode::code(10),
        ])->named('carte', CatalogPart::Payroll);
    }

    /** The natures of operation (conception § 17.3.4), told apart by `kind`. */
    private static function operation(): FormatNode
    {
        $purchaseLine = FormatNode::object([
            'designation?' => FormatNode::text(120),
            'article?' => FormatNode::code(),
            'account' => FormatNode::account(),
            'unit?' => FormatNode::text(10),
            'quantity' => FormatNode::quantity(),
            'price' => FormatNode::signedAmount(),
            'rate' => FormatNode::rate(),
        ]);
        $purchase = [
            'supplier' => FormatNode::code(),
            'number' => FormatNode::text(40),
            'due?' => FormatNode::date(),
            'order?' => FormatNode::text(40),
            'vat_category?' => FormatNode::choice(['intracommunity', 'reverse_charge', 'import']),
            'lines' => FormatNode::list($purchaseLine, 20),
            'paper?' => FormatNode::boolean(),
        ];
        $saleLines = FormatNode::list(FormatNode::object([
            'article' => FormatNode::code(),
            'quantity' => FormatNode::quantity(),
            'price?' => FormatNode::amount(),
            'discount?' => FormatNode::rate(),
            'rate?' => FormatNode::rate(),
        ]), 30);
        $numbered = ['number' => 'Peyra numérote les ventes et les avoirs dans la numérotation du dossier ; une vente se désigne par sa « ref ».'];
        $asset = FormatNode::object([
            'code' => FormatNode::code(10),
            'label' => FormatNode::text(120),
            'account' => FormatNode::account(),
            'depreciation_account?' => FormatNode::account(),
            'in_service_on' => FormatNode::date(),
            'method' => FormatNode::choice(DepreciationMethod::class),
            'years?' => FormatNode::integer(1, 50),
            'fiscal_declining?' => FormatNode::boolean(),
            'components?' => FormatNode::list(FormatNode::object([
                'label' => FormatNode::text(120),
                'cost' => FormatNode::amount(),
                'years' => FormatNode::integer(1, 50),
            ]), 10),
        ]);
        // A loan taken during the period is released on the operation's date: the opening's loan without `released_on`.
        $loan = [];
        $opening = self::loan();
        foreach ($opening->fields as $key => $node) {
            if ('released_on' !== $key) {
                $loan[$key.(\in_array($key, $opening->required, true) ? '' : '?')] = $node;
            }
        }

        $variants = [
            BuildOperationKind::Purchase->value => FormatNode::object($purchase),
            BuildOperationKind::PurchaseCredit->value => FormatNode::object($purchase + ['credits' => FormatNode::text(40)]),
            BuildOperationKind::Asset->value => FormatNode::object($purchase + ['asset' => $asset]),
            BuildOperationKind::Sale->value => FormatNode::object([
                'customer' => FormatNode::code(),
                'reference?' => FormatNode::text(40),
                'lines' => $saleLines,
                'paper?' => FormatNode::boolean(),
            ], $numbered),
            BuildOperationKind::SaleCredit->value => FormatNode::object([
                'customer' => FormatNode::code(),
                'credits' => FormatNode::code(30),
                'lines' => $saleLines,
                'paper?' => FormatNode::boolean(),
            ], $numbered),
            BuildOperationKind::CashSales->value => FormatNode::object([
                'method' => FormatNode::choice(['cash', 'card']),
                'account' => FormatNode::account(),
                'takings' => FormatNode::list(FormatNode::object([
                    'rate' => FormatNode::rate(),
                    'amount' => FormatNode::amount(),
                ]), 5),
            ]),
            BuildOperationKind::Settlement->value => FormatNode::object([
                'third_party' => FormatNode::code(),
                'invoices' => FormatNode::list(FormatNode::text(40), 50),
                'advances?' => FormatNode::boolean(),
                'bank?' => FormatNode::account(),
                'method?' => FormatNode::choice(PaymentMethod::class),
                'amount?' => FormatNode::amount(),
                'discount?' => FormatNode::rate(),
                'cleared_on?' => FormatNode::date(),
            ]),
            BuildOperationKind::Advance->value => FormatNode::object([
                'third_party' => FormatNode::code(),
                'amount' => FormatNode::amount(),
                'bank' => FormatNode::account(),
                'nature' => FormatNode::choice(['goods', 'services']),
                'rate?' => FormatNode::rate(),
            ]),
            BuildOperationKind::Bank->value => FormatNode::object([
                'bank' => FormatNode::account(),
                'label' => FormatNode::text(120),
                'account' => FormatNode::account(),
                'amount' => FormatNode::signedAmount(),
                'rate?' => FormatNode::rate(),
                'booked?' => FormatNode::boolean(),
            ]),
            BuildOperationKind::Transfer->value => FormatNode::object([
                'from' => FormatNode::account(),
                'to' => FormatNode::account(),
                'amount' => FormatNode::amount(),
            ]),
            BuildOperationKind::AssetDisposal->value => FormatNode::object([
                'asset' => FormatNode::code(10),
                'price' => FormatNode::amount(),
                'buyer?' => FormatNode::code(),
            ]),
            BuildOperationKind::Loan->value => FormatNode::object($loan),
            BuildOperationKind::Capital->value => FormatNode::object([
                'amount' => FormatNode::amount(),
                'paid_up?' => FormatNode::amount(),
                'bank' => FormatNode::account(),
            ]),
            BuildOperationKind::Allocation->value => FormatNode::object([
                'dividends?' => FormatNode::amount(),
                'legal_reserve?' => FormatNode::amount(),
                'other_reserves?' => FormatNode::amount(),
                'retained_earnings?' => FormatNode::signedAmount(),
            ]),
            BuildOperationKind::DividendsPaid->value => FormatNode::object([
                'bank' => FormatNode::account(),
            ]),
            BuildOperationKind::BadDebt->value => FormatNode::object([
                'invoice' => FormatNode::text(40),
                'rate?' => FormatNode::rate(),
            ]),
            BuildOperationKind::TaxNotice->value => FormatNode::object([
                'tax' => FormatNode::choice(['cfe', 'property_tax', 'other']),
                'label' => FormatNode::text(120),
                'due' => FormatNode::date(),
                'amount' => FormatNode::amount(),
                'bank' => FormatNode::account(),
            ]),
            BuildOperationKind::StockCount->value => FormatNode::object([
                'counts' => FormatNode::list(FormatNode::object([
                    'article' => FormatNode::code(),
                    'quantity' => FormatNode::quantity(),
                ]), 500),
            ]),
            BuildOperationKind::Entry->value => FormatNode::object([
                'journal' => FormatNode::code(6),
                'document' => FormatNode::text(40),
                'label' => FormatNode::text(120),
                'lines' => FormatNode::list(FormatNode::object([
                    'account' => FormatNode::account(),
                    'third_party?' => FormatNode::code(),
                    'label?' => FormatNode::text(120),
                    'debit?' => FormatNode::amount(),
                    'credit?' => FormatNode::amount(),
                ]), 50),
            ]),
        ];

        return FormatNode::union('kind', 'operation', $variants, [
            'date' => FormatNode::date(),
            'ref?' => FormatNode::code(30),
        ])->named('operation', CatalogPart::OperationKinds);
    }

    /** The gestures of an answer key (conception § 17.3.5), told apart by `gesture`. */
    private static function gesture(): FormatNode
    {
        $none = FormatNode::object([]);
        $variants = [
            BuildGestureKind::ProcessPieces->value => FormatNode::object([
                'pieces' => FormatNode::list(FormatNode::object([
                    'supplier' => FormatNode::code(),
                    'number' => FormatNode::text(40),
                    'accounts?' => FormatNode::list(FormatNode::account(), 6),
                    'set_aside?' => FormatNode::boolean(),
                ]), 20),
            ]),
            BuildGestureKind::Vat->value => $none,
            BuildGestureKind::Dotations->value => $none,
            BuildGestureKind::Inventory->value => FormatNode::object([
                'accruals?' => FormatNode::list(FormatNode::object([
                    'nature' => FormatNode::choice(['cca', 'pca', 'fnp', 'fae', 'aar', 'aae', 'cap']),
                    'label' => FormatNode::text(120),
                    'account' => FormatNode::account(),
                    'amount' => FormatNode::amount(),
                    'vat?' => FormatNode::amount(),
                    'from?' => FormatNode::date(),
                    'to?' => FormatNode::date(),
                    'third_party?' => FormatNode::code(),
                    'counterpart?' => FormatNode::account(),
                ]), 30),
                'stocks?' => FormatNode::list(FormatNode::object([
                    'account' => FormatNode::account(),
                    'final' => FormatNode::amount(),
                    'impairment?' => FormatNode::amount(),
                ]), 10),
                'receivables?' => FormatNode::list(FormatNode::object([
                    'third_party' => FormatNode::code(),
                    'status' => FormatNode::choice(['doubtful', 'lost']),
                    'amount' => FormatNode::amount(),
                    'rate' => FormatNode::rate(),
                    'loss' => FormatNode::rate(),
                ]), 20),
            ]),
            BuildGestureKind::CorporateTax->value => $none,
            BuildGestureKind::Validate->value => $none,
            BuildGestureKind::Close->value => $none,
            BuildGestureKind::Hire->value => self::employee(),
            BuildGestureKind::Terms->value => self::terms(),
            BuildGestureKind::Exit->value => self::exit(),
            BuildGestureKind::PayrollMonth->value => FormatNode::object([
                'month' => FormatNode::month(),
                'elements' => FormatNode::map('<matricule>', self::CODE_KEY, self::card(), 40),
                'propose?' => FormatNode::list(FormatNode::code(10), 40),
                'post?' => FormatNode::boolean(),
            ]),
            BuildGestureKind::CostStudy->value => FormatNode::object([
                'label' => FormatNode::text(120),
                'axis' => FormatNode::code(),
                'start' => FormatNode::date(),
                'end' => FormatNode::date(),
                'direct_accounts?' => FormatNode::text(200),
                'labour_rate' => FormatNode::amount(),
                'centres' => FormatNode::list(FormatNode::object([
                    'section' => FormatNode::code(),
                    'role' => FormatNode::choice(CostCentreRole::class),
                    'key?' => FormatNode::text(300),
                    'unit?' => FormatNode::text(80),
                    'quantity?' => FormatNode::quantity(),
                    'variable?' => FormatNode::rate(),
                    'normal?' => FormatNode::quantity(),
                ]), 20),
                'products' => FormatNode::list(FormatNode::object([
                    'article' => FormatNode::code(),
                    'produced' => FormatNode::quantity(),
                    'sold' => FormatNode::quantity(),
                    'price' => FormatNode::amount(),
                    'hours?' => FormatNode::quantity(),
                    'specific?' => FormatNode::amount(),
                    'units?' => FormatNode::text(300),
                    'materials?' => FormatNode::text(500),
                ]), 20),
            ]),
            BuildGestureKind::Queries->value => FormatNode::object([
                'queries' => FormatNode::map('<tâche>', self::CODE_KEY, FormatNode::text(4000), 20),
            ]),
        ];

        return FormatNode::union('gesture', '', $variants)->named('geste', CatalogPart::Gestures);
    }

    /**
     * @param array<string, FormatNode> $paths
     * @param list<string>              $optional
     */
    private static function flatten(FormatNode $node, string $path, array &$paths, array &$optional): void
    {
        $paths[$path] = $node;
        if (null !== $node->name) {
            return;
        }
        $item = $node->item;
        if (FormatNodeKind::Object === $node->kind) {
            self::fields($node->fields, $node->required, $path, $paths, $optional);
        } elseif (null !== $item && FormatNodeKind::Object === $item->kind && null === $item->name) {
            $prefix = FormatNodeKind::List === $node->kind ? $path.'[]' : $path.'.'.$node->keyLabel;
            self::fields($item->fields, $item->required, $prefix, $paths, $optional);
        }
    }

    /**
     * @param array<string, FormatNode> $fields
     * @param list<string>              $required
     * @param array<string, FormatNode> $paths
     * @param list<string>              $optional
     */
    private static function fields(array $fields, array $required, string $path, array &$paths, array &$optional): void
    {
        foreach ($fields as $key => $child) {
            $at = FormatReader::at($path, $key);
            if (!\in_array($key, $required, true)) {
                $optional[] = $at;
            }
            self::flatten($child, $at, $paths, $optional);
        }
    }

    /**
     * @param array<string, FormatNode> $paths
     * @param list<string>              $optional
     */
    private static function flattenNamed(FormatNode $node, array &$paths, array &$optional): void
    {
        $name = $node->name ?? throw new \LogicException('A named node.');
        $paths[$name] = $node;
        if (FormatNodeKind::Union !== $node->kind) {
            self::fields($node->fields, $node->required, $name, $paths, $optional);

            return;
        }
        $common = '' === $node->commonName ? $name : $node->commonName;
        $paths[$common.'.'.$node->discriminator] = FormatNode::choice(array_keys($node->variants));
        self::fields($node->fields, $node->required, $common, $paths, $optional);
        foreach ($node->variants as $variant => $object) {
            $paths[$variant] = $object;
            if (null === $object->name) {
                self::fields($object->fields, $object->required, $variant, $paths, $optional);
            }
        }
    }

    /** @param array<string, FormatNode> $found */
    private static function collect(FormatNode $node, array &$found): void
    {
        if (null !== $node->name) {
            if (isset($found[$node->name])) {
                return;
            }
            $found[$node->name] = $node;
        }
        foreach ([...array_values($node->fields), ...array_values($node->variants)] as $child) {
            self::collect($child, $found);
        }
        if (null !== $node->item) {
            self::collect($node->item, $found);
        }
    }
}
