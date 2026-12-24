<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PayrollBodyKind;
use App\Service\Document\Generator\InvoiceCalculator;
use App\Service\Document\Generator\InvoiceLine;
use App\Service\Document\Generator\InvoiceOperation;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Build\Validation\BuildValidation;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Plan\PayrollItemDraft;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use App\Tests\Service\Tax\Vat\VatFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validator's families 2 to 5 (conception § 17.4.2, steps 10.3 and 10.4a), on primitives: the corpus `mini` is
 * accepted chunk by chunk, each refusal code of the order, the perimeter, the references, the fictitious identifiers and
 * the accounting coherence comes from one change to one of its chunks, at the path of that change, and the preview gives
 * what the calculations of Peyra give.
 */
final class BuildValidatorTest extends TestCase
{
    use StandardPlanFixture, VatFixture {
        VatFixture::regulatoryOn insteadof StandardPlanFixture;
    }

    private const string MINI = __DIR__.'/../../../../Fixtures/Build/mini/';

    /** The corpus in the order of a construction. */
    private const array ORDER = ['societe', 'ouverture', 'scenario', 'operations-2026-01', 'paie-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'];

    /** The reference chart of the tests: the accounts `mini` names, padded to six digits, and a few others. */
    private const array ACCOUNTS = ['101300', '106100', '110000', '215400', '281540', '401000', '411000', '419000', '437200', '445660', '512000', '601000', '607000', '627000', '641100', '681120', '701000'];

    public function testTheMiniCorpusIsAcceptedChunkByChunk(): void
    {
        $accepted = [];
        foreach (self::ORDER as $file) {
            $result = (new BuildValidator())->validate(self::text($file), self::references()->withConstruction($accepted, \count($accepted)));
            self::assertTrue($result->isAccepted(), $file.' : '.json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE));
            self::assertNull($result->refusal);
            $accepted[] = $result->document ?? throw new \LogicException('Accepted.');
        }
    }

    /** A code auxiliaire given without `account` sits on the catalogue's default collective (recette 10.17: it was refused). */
    public function testAnAuxiliaryWithoutAccountTakesTheDefaultCollective(): void
    {
        $societe = self::data('societe');
        $thirdParties = $societe['third_parties'] ?? null;
        self::assertIsArray($thirdParties);
        $supplier = $thirdParties[1] ?? null;
        self::assertIsArray($supplier);
        self::assertSame('401MINO', $supplier['auxiliary'] ?? null);
        unset($supplier['account']);
        $thirdParties[1] = $supplier;
        $societe['third_parties'] = $thirdParties;

        $result = (new BuildValidator())->validate($societe, self::references()->withConstruction([], 0));

        self::assertTrue($result->isAccepted(), json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * 310000, 370000, 530000 and 580000 are in the reference copy since step 10.Q: a `chart` that still names them (as
     * `mini` does) renames them and is not refused, but naming one twice, or naming another reference account, is.
     */
    public function testTheFourTwoDigitAccountsOfTheReferenceMayStillBeNamedOnce(): void
    {
        $references = new BuildReferences(
            [['from' => null, 'accounts' => [...self::ACCOUNTS, '310000', '370000', '530000', '580000']]],
            [2025, 2026],
            ['3222' => ['N1', 'N2']],
            ['A1.1', 'A1.2'],
            ['1000', '3000'],
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            self::regulatoryAt(...),
            payrollPlan: self::plan(),
        );
        $societe = self::data('societe');
        $accepted = (new BuildValidator())->validate($societe, $references->withConstruction([], 0));
        self::assertTrue($accepted->isAccepted(), json_encode($accepted->refusal?->toArray(), \JSON_UNESCAPED_UNICODE) ?: '');

        $chart = $societe['chart'] ?? null;
        self::assertIsArray($chart);
        foreach ([['number' => '530000', 'label' => 'Caisse bis'], ['number' => '601000', 'label' => 'Achats']] as $added) {
            $result = (new BuildValidator())->validate(self::set($societe, ['chart'], [...$chart, $added]), $references->withConstruction([], 0));
            self::assertSame(BuildRefusalCode::Duplicate, $result->refusal?->code, $added['number']);
            self::assertSame('chart['.\count($chart).'].number', $result->refusal->path);
        }
    }

    public function testThePreviewOfTheOpening(): void
    {
        $preview = self::preview('ouverture')->toArray();

        self::assertSame([
            ['account' => '215400', 'label' => 'Immobilisation IM001', 'debit' => '24000.00', 'credit' => '0.00'],
            ['account' => '281540', 'label' => 'Amortissements IM001', 'debit' => '0.00', 'credit' => '6800.00'],
            ['account' => '310000', 'label' => 'Stock d’ouverture', 'debit' => '185.00', 'credit' => '0.00'],
            ['account' => '411000', 'label' => 'F25-0042 du 15/12/2025', 'debit' => '480.00', 'credit' => '0.00'],
            ['account' => '120000', 'label' => 'Résultat de l’exercice précédent', 'debit' => '0.00', 'credit' => '13600.00'],
            ['account' => '431000', 'label' => 'Paie de décembre 2025', 'debit' => '0.00', 'credit' => '952.04'],
            ['account' => '437100', 'label' => 'Paie de décembre 2025', 'debit' => '0.00', 'credit' => '204.49'],
            ['account' => '442100', 'label' => 'Paie de décembre 2025', 'debit' => '0.00', 'credit' => '57.73'],
        ], $preview['derived']);
        // 18 500 + 150 - 11 000 on the lines, 24 000 - 6 800 + 185 + 480 - 13 600 derived, less the social debts of
        // December 952,04 + 204,49 + 57,73 = 1 214,26: 11 915,00 - 1 214,26 = 10 700,74 carried to the credit.
        self::assertSame(['account' => '110000', 'debit' => '0.00', 'credit' => '10700.74'], $preview['balancing']);
    }

    /**
     * The payroll of the opening played by the payroll's engine itself: the December 2025 payslips of S001 and S002
     * computed directly (PayslipCalculator, the standard plan without agreement, `mini`'s establishment), whose nets the
     * preview shows and whose contributions and withholding the opening owes at 31/12 - 431 and 437 the contributions of
     * both sides, 4421 the withholding (December's salaries are paid in December, 421 owes nothing).
     */
    public function testTheOpeningOwesTheContributionsOfItsLastMonthOfPay(): void
    {
        $preview = self::preview('ouverture');
        $input = static fn (PayslipEmployee $employee): PayslipInput => new PayslipInput($employee, new PayslipVariables(), self::regulatoryOn('2025-12-31'), self::standardPlan(), new PayslipEstablishment('2', '1.5', null, '151.67'), PayslipYearToDate::none());
        $marc = PayslipCalculator::calculate($input(new PayslipEmployee('Marc Fournil', false, ContractType::Permanent, '151.67', Money::euros('2200.00'), BigDecimal::of('3.2'), new \DateTimeImmutable('2019-09-02'))));
        $lea = PayslipCalculator::calculate($input(new PayslipEmployee('Léa Comptoir', false, ContractType::Permanent, '104', Money::euros('1250.00'), BigDecimal::of('0'), new \DateTimeImmutable('2024-02-01'))));

        self::assertSame([
            ['path' => 'payroll_months[0].elements.S001', 'month' => '2025-12', 'number' => 'S001', 'name' => 'Marc Fournil', 'gross' => '2200.00', 'net_pay' => (string) $marc->totals->netPay->toDecimal()],
            ['path' => 'payroll_months[0].elements.S002', 'month' => '2025-12', 'number' => 'S002', 'name' => 'Léa Comptoir', 'gross' => '1250.00', 'net_pay' => (string) $lea->totals->netPay->toDecimal()],
        ], $preview->toArray()['payslips']);
        $contributions = Money::sum([$marc->totals->employeeContributions, $marc->totals->employerContributions, $lea->totals->employeeContributions, $lea->totals->employerContributions]);
        self::assertSame((string) $contributions->toDecimal(), (string) ($preview->derivedBalance('431000') ?? Money::zero())->plus($preview->derivedBalance('437100') ?? Money::zero())->negated()->toDecimal());
        self::assertSame((string) $marc->totals->withholdingTax->plus($lea->totals->withholdingTax)->toDecimal(), (string) $preview->derivedBalance('442100')?->negated()->toDecimal());
        self::assertNull($preview->derivedBalance('421000'));
    }

    public function testThePreviewOfTheOperations(): void
    {
        $preview = self::preview('operations-2026-01');

        // The totals of InvoiceCalculator and SalesComputation: 40 × 18,50 at 5,5 %, 300 × 2,40 at 5,5 %.
        $purchase = InvoiceCalculator::print(new InvoiceOperation('F0001', 'MV-26-0004', new \DateTimeImmutable('2026-01-06'), null, null, [
            new InvoiceLine('Farine T65, sac de 25 kg', BigDecimal::of('40'), Money::euros('18.50'), BigDecimal::of('5.5')),
        ], null, []), null);
        self::assertSame([
            ['path' => 'operations[0]', 'kind' => 'purchase', 'third_party' => 'F0001', 'number' => 'MV-26-0004', 'excluding_tax' => (string) $purchase->totalExcludingTax->toDecimal(), 'vat' => (string) $purchase->totalVat->toDecimal(), 'including_tax' => (string) $purchase->totalIncludingTax->toDecimal()],
            ['path' => 'operations[1]', 'kind' => 'sale', 'third_party' => 'C0001', 'number' => 'V-JAN-1', 'excluding_tax' => '720.00', 'vat' => '39.60', 'including_tax' => '759.60'],
        ], $preview->toArray()['pieces']);
        self::assertSame('780.70', (string) $purchase->totalIncludingTax->toDecimal());
        // The bank: 18 500 + 480 received - 12 of fees; the till untouched.
        self::assertSame([
            ['month' => '2026-01', 'account' => '512110', 'balance' => '18968.00'],
            ['month' => '2026-01', 'account' => '530000', 'balance' => '150.00'],
        ], $preview->toArray()['cash']);
    }

    /**
     * An advance, received in the month or carried by the opening with the VAT it declared, carries its VAT at its
     * imputation, goods and services alike (CGI art. 269-2-a); a rate on another opening line is refused.
     */
    public function testAnAdvanceCarriesItsVat(): void
    {
        $opening = self::set(self::data('ouverture'), ['opening', 'lines', 4], ['account' => '419100', 'third_party' => 'C0001', 'label' => 'Acompte', 'credit' => '100.00', 'rate' => '20']);
        $accepted = [...self::accepted(['societe']), BuildDocumentReader::fromData($opening), ...self::accepted(['scenario'])];
        $operations = self::set(self::data('operations-2026-01'), ['operations'], [
            ['kind' => 'advance', 'date' => '2026-01-05', 'third_party' => 'C0001', 'amount' => '60.00', 'bank' => '512110', 'nature' => 'goods'],
            ['kind' => 'sale', 'date' => '2026-01-09', 'ref' => 'V-JAN-1', 'customer' => 'C0001', 'lines' => [['article' => 'PAIN', 'quantity' => '300']]],
            ['kind' => 'settlement', 'date' => '2026-01-14', 'third_party' => 'C0001', 'invoices' => ['V-JAN-1'], 'advances' => true, 'bank' => '512110', 'method' => 'transfer'],
        ]);

        $preview = (new BuildValidator())->validate($operations, self::references()->withConstruction($accepted, 3))->preview ?? throw new \LogicException('Accepted.');

        $row = static fn (array $row): array => [(string) $row['amount']->toDecimal(), $row['rate']];
        self::assertSame([['60.00', '20']], array_map($row, $preview->amountsAt('operations[0]', 'advance')));
        // The opening's 100,00 HT is 120,00 with its VAT, imputed first, then the month's 60,00; 759,60 - 180,00 paid.
        self::assertSame([['120.00', '20'], ['60.00', '20']], array_map($row, $preview->amountsAt('operations[2]', 'imputed')));
        self::assertSame('579.60', (string) $preview->settlementAt('operations[2]')?->toDecimal());

        $refused = (new BuildValidator())->validate(self::set(self::data('ouverture'), ['opening', 'lines', 0, 'rate'], '20'), self::references()->withConstruction(self::accepted(['societe']), 1));
        self::assertSame([BuildRefusalCode::VatCategory, 'opening.lines[0].rate'], [$refused->refusal?->code, $refused->refusal?->path]);
    }

    /** The dossier's own rubriques join the plan once checked like their fiche: a code the standard plan holds is refused. */
    public function testTheDossiersOwnRubriques(): void
    {
        $item = ['code' => '2010', 'label' => 'Complémentaire santé', 'kind' => 'contribution', 'base' => 'flat', 'employee' => ['source' => 'amount', 'value' => '20.00'], 'employer' => ['source' => 'amount', 'value' => '20.00'], 'body' => 'health', 'line' => 'complementary_health'];
        $accepted = self::accepted(['societe']);
        $opening = self::set(self::data('ouverture'), ['payroll', 'bodies', 2], ['kind' => 'health', 'name' => 'Mutuelle du Forez (fictive)', 'reference' => 'FICTIF-SANTE-0001', 'account' => '437200']);
        $validate = static fn (array $items): BuildValidation => (new BuildValidator())->validate(self::set($opening, ['payroll', 'items'], $items), self::references()->withConstruction($accepted, 1));

        // 20,00 withheld from each of the two payslips of December, 20,00 more from the employer: 80,00 owed to the body.
        $result = $validate([$item]);
        $preview = $result->preview ?? throw new \LogicException((string) json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE));
        self::assertSame('-80.00', (string) $preview->derivedBalance('437200')?->toDecimal());
        self::assertNull(self::preview('ouverture')->derivedBalance('437200'));

        $standard = self::plan()['items'][0]['draft']->code;
        $refused = $validate([['code' => $standard] + $item])->refusal;
        self::assertSame([BuildRefusalCode::PayrollSettings, 'payroll.items[0].code'], [$refused?->code, $refused?->path]);
    }

    public function testTheMonthsComeInEitherOrder(): void
    {
        $accepted = self::accepted(['societe', 'ouverture', 'scenario', 'operations-2026-01', 'operations-2026-02', 'paie-2026-01']);

        self::assertTrue((new BuildValidator())->validate(self::text('paie-2026-02'), self::references()->withConstruction($accepted, \count($accepted)))->isAccepted());
    }

    /**
     * One change to one chunk of `mini` per refusal code of families 2 to 4.
     *
     * @return iterable<string, array{0: BuildRefusalCode, 1: string, 2: \Closure(array<array-key, mixed>): array<array-key, mixed>, 3: string, 4?: ?list<string>, 5?: ?int}>
     */
    public static function refusals(): iterable
    {
        $same = static fn (array $d): array => $d;

        yield 'order.out_of_order' => [BuildRefusalCode::OutOfOrder, 'scenario', $same, 'chunk', ['societe']];
        yield 'order.no_payroll' => [BuildRefusalCode::NoPayroll, 'ouverture', static function (array $d): array {
            unset($d['payroll']);

            return $d;
        }, 'employees'];
        yield 'order.exercises' => [BuildRefusalCode::Exercises, 'societe', static fn (array $d): array => self::set($d, ['exercises', 0, 'end'], '2025-12-30'), 'exercises[0].end'];
        yield 'order.dossier_date' => [BuildRefusalCode::DossierDate, 'societe', static fn (array $d): array => self::set($d, ['dossier_date'], '2027-01-15'), 'dossier_date'];
        yield 'order.period_start' => [BuildRefusalCode::PeriodStart, 'operations-2026-01', static fn (array $d): array => self::set($d, ['period', 'from'], '2026-01-02'), 'period.from'];
        yield 'order.period_reversed' => [BuildRefusalCode::PeriodReversed, 'operations-2026-01', static fn (array $d): array => self::set($d, ['period', 'to'], '2025-12-31'), 'period.to'];
        yield 'order.period_end' => [BuildRefusalCode::PeriodEnd, 'operations-2026-01', static fn (array $d): array => self::set($d, ['period', 'to'], '2026-01-30'), 'period.to'];
        yield 'order.beyond_dossier_date' => [BuildRefusalCode::BeyondDossierDate, 'operations-2026-02', static fn (array $d): array => self::set($d, ['period', 'to'], '2026-03-31'), 'period.to'];
        yield 'order.outside_period' => [BuildRefusalCode::OutsidePeriod, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 3, 'date'], '2026-02-02'), 'operations[3].date'];
        yield 'order.outside_exercise' => [BuildRefusalCode::OutsideExercise, 'scenario', static fn (array $d): array => self::set($d, ['events', 0, 'date'], '2027-03-01'), 'events[0].date'];
        yield 'order.opening_date' => [BuildRefusalCode::OpeningDate, 'ouverture', static fn (array $d): array => self::set($d, ['open_invoices', 0, 'date'], '2026-01-02'), 'open_invoices[0].date'];
        yield 'order.payroll_months' => [BuildRefusalCode::PayrollMonths, 'paie-2026-01', static fn (array $d): array => self::set($d, ['months', 0, 'month'], '2026-02'), 'months'];
        yield 'order.unbooked_reconciled' => [BuildRefusalCode::UnbookedReconciled, 'operations-2026-02', static fn (array $d): array => self::set(self::set($d, ['operations', 3, 'booked'], false), ['operations', 3, 'date'], '2026-02-13'), 'operations[3].booked'];

        yield 'scope.legal_form' => [BuildRefusalCode::LegalForm, 'societe', static fn (array $d): array => self::set($d, ['company', 'legal_form'], 'ei'), 'company.legal_form'];
        yield 'scope.tax_regime' => [BuildRefusalCode::TaxRegime, 'societe', static fn (array $d): array => self::set($d, ['company', 'profit_tax_regime'], 'is_real_simplified'), 'company.profit_tax_regime'];
        yield 'scope.vat_regime' => [BuildRefusalCode::VatRegime, 'societe', static fn (array $d): array => self::set($d, ['company', 'vat_regime'], 'real_simplified'), 'company.vat_regime'];
        yield 'scope.agreement' => [BuildRefusalCode::Agreement, 'ouverture', static fn (array $d): array => self::set($d, ['payroll', 'agreement'], '9999'), 'payroll.agreement'];
        yield 'scope.regulatory_year' => [BuildRefusalCode::RegulatoryYear, 'societe', static fn (array $d): array => self::set(self::set($d, ['exercises'], [
            ['code' => '2026', 'start' => '2026-01-01', 'end' => '2026-12-31', 'closed' => true],
            ['code' => '2027', 'start' => '2027-01-01', 'end' => '2027-12-31', 'closed' => false],
        ]), ['dossier_date'], '2027-02-28'), 'exercises'];
        yield 'scope.build_limit' => [BuildRefusalCode::BuildLimit, 'societe', $same, '', [], 40];

        yield 'ref.duplicate' => [BuildRefusalCode::Duplicate, 'societe', static fn (array $d): array => self::set($d, ['third_parties', 1, 'code'], 'C0001'), 'third_parties[1].code'];
        yield 'ref.account_unknown' => [BuildRefusalCode::AccountUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 0, 'lines', 0, 'account'], '609999'), 'operations[0].lines[0].account'];
        yield 'ref.journal_unknown' => [BuildRefusalCode::JournalUnknown, 'societe', static fn (array $d): array => self::set($d, ['banks', 0, 'journal'], 'BQ9'), 'banks[0].journal'];
        yield 'ref.bank_unknown' => [BuildRefusalCode::BankUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 2, 'bank'], '512900'), 'operations[2].bank'];
        yield 'ref.third_party_unknown' => [BuildRefusalCode::ThirdPartyUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 0, 'supplier'], 'F0099'), 'operations[0].supplier'];
        yield 'ref.article_unknown' => [BuildRefusalCode::ArticleUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 1, 'lines', 0, 'article'], 'BAGUETTE'), 'operations[1].lines[0].article'];
        yield 'ref.employee_unknown' => [BuildRefusalCode::EmployeeUnknown, 'paie-2026-01', static fn (array $d): array => self::set($d, ['months', 0, 'elements'], ['S001' => [], 'S009' => []]), 'months[0].elements.S009'];
        yield 'ref.asset_unknown' => [BuildRefusalCode::AssetUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], ['kind' => 'asset_disposal', 'date' => '2026-01-20', 'asset' => 'IM009', 'price' => '100.00']), 'operations[4].asset'];
        yield 'ref.invoice_unknown' => [BuildRefusalCode::InvoiceUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 2, 'invoices'], ['F25-9999']), 'operations[2].invoices[0]'];
        yield 'ref.level_unknown' => [BuildRefusalCode::LevelUnknown, 'ouverture', static fn (array $d): array => self::set($d, ['employees', 0, 'terms', 0, 'level'], 'N9'), 'employees[0].terms[0].level'];
        yield 'ref.payroll_item_unknown' => [BuildRefusalCode::PayrollItemUnknown, 'paie-2026-01', static fn (array $d): array => self::set($d, ['months', 0, 'elements', 'S002', 'quantity'], ['9999' => '4']), 'months[0].elements.S002.quantity.9999'];
        yield 'ref.activity_unknown' => [BuildRefusalCode::ActivityUnknown, 'missions', static fn (array $d): array => self::set($d, ['missions', 0, 'activities'], ['Z9.9']), 'missions[0].activities[0]'];
        yield 'ref.analytics_unknown' => [BuildRefusalCode::AnalyticsUnknown, 'missions', static fn (array $d): array => self::set($d, ['missions', 0, 'answer', 1], [
            'gesture' => 'cost_study', 'label' => 'Coût du pain', 'axis' => 'AX1', 'start' => '2026-01-01', 'end' => '2026-02-28', 'labour_rate' => '25.00',
            'centres' => [['section' => 'S1', 'role' => 'production']],
            'products' => [['article' => 'PAIN', 'produced' => '100', 'sold' => '100', 'price' => '2.40']],
        ]), 'missions[0].answer[1].axis'];

        yield 'fiction.siren' => [BuildRefusalCode::Siren, 'societe', static fn (array $d): array => self::set($d, ['company', 'siren'], '999300122'), 'company.siren'];
        yield 'fiction.siret' => [BuildRefusalCode::Siret, 'societe', static fn (array $d): array => self::set($d, ['company', 'nic'], '00005'), 'company.nic'];
        yield 'fiction.iban' => [BuildRefusalCode::Iban, 'societe', static fn (array $d): array => self::set($d, ['company', 'iban'], 'FR7612345000010000000000099'), 'company.iban'];
        yield 'fiction.nir' => [BuildRefusalCode::Nir, 'ouverture', static fn (array $d): array => self::set($d, ['employees', 0, 'nir'], '185044218700157'), 'employees[0].nir'];
        yield 'fiction.vat' => [BuildRefusalCode::VatNumber, 'societe', static fn (array $d): array => self::set($d, ['third_parties', 0, 'vat'], 'FR12999300125'), 'third_parties[0].vat'];
        yield 'fiction.email' => [BuildRefusalCode::Email, 'societe', static fn (array $d): array => self::set($d, ['third_parties', 0, 'email'], 'compta@cafe-des-arts.fr'), 'third_parties[0].email'];
        yield 'fiction.phone' => [BuildRefusalCode::Phone, 'societe', static fn (array $d): array => self::set($d, ['third_parties', 0, 'phone'], '04 77 00 00 31'), 'third_parties[0].phone'];
        yield 'fiction.body' => [BuildRefusalCode::Body, 'ouverture', static fn (array $d): array => self::set($d, ['payroll', 'bodies', 0, 'name'], 'Urssaf Loire'), 'payroll.bodies[0].name'];

        $entry = static fn (array $lines): array => ['kind' => 'entry', 'date' => '2026-01-31', 'journal' => 'OD', 'document' => 'OD-01', 'label' => 'Écriture', 'lines' => $lines];
        $subscription = ['label' => 'Location du pétrin', 'supplier' => 'F0001', 'account' => '607000', 'amount' => '120.00', 'rate' => '20', 'day' => 5, 'first_month' => '2026-01', 'occurrences' => 12, 'pattern' => 'LOC-{AAAA}-{MM}'];
        yield 'accounting.balancing_account' => [BuildRefusalCode::BalancingAccount, 'ouverture', static fn (array $d): array => self::set($d, ['opening', 'balancing_account'], '101300'), 'opening.balancing_account'];
        yield 'accounting.account_class' => [BuildRefusalCode::AccountClass, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 0, 'lines', 0, 'account'], '701000'), 'operations[0].lines[0].account'];
        yield 'accounting.entry_unbalanced' => [BuildRefusalCode::EntryUnbalanced, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], $entry([['account' => '627000', 'debit' => '10.00'], ['account' => '512110', 'credit' => '9.00']])), 'operations[4].lines'];
        yield 'accounting.entry_computed' => [BuildRefusalCode::EntryComputed, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], $entry([['account' => '401000', 'debit' => '10.00'], ['account' => '512110', 'credit' => '10.00']])), 'operations[4].lines[0].account'];
        yield 'vat.rate_unknown' => [BuildRefusalCode::VatRateUnknown, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 0, 'lines', 0, 'rate'], '19.6'), 'operations[0].lines[0].rate'];
        yield 'vat.category' => [BuildRefusalCode::VatCategory, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 0, 'vat_category'], 'intracommunity'), 'operations[0].vat_category'];
        yield 'accounting.invoice_settled' => [BuildRefusalCode::InvoiceSettled, 'operations-2026-02', static fn (array $d): array => self::set(self::set($d, ['operations', 2, 'third_party'], 'C0001'), ['operations', 2, 'invoices'], ['F25-0042']), 'operations[2].invoices[0]'];
        yield 'accounting.beyond_due' => [BuildRefusalCode::BeyondDue, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 2, 'amount'], '500.00'), 'operations[2].amount'];
        yield 'accounting.stock_negative' => [BuildRefusalCode::StockNegative, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], [
            'kind' => 'purchase_credit', 'date' => '2026-01-20', 'supplier' => 'F0001', 'number' => 'AV-26-0001', 'credits' => 'MV-26-0004',
            'lines' => [['article' => 'FARINE', 'account' => '601100', 'quantity' => '11', 'price' => '18.50', 'rate' => '5.5']],
        ]), 'operations[4].lines[0].quantity'];
        yield 'accounting.cash_negative' => [BuildRefusalCode::CashNegative, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], ['kind' => 'transfer', 'date' => '2026-01-20', 'from' => '530000', 'to' => '512110', 'amount' => '200.00']), 'operations[4].amount'];
        yield 'accounting.asset_not_in_service' => [BuildRefusalCode::AssetNotInService, 'operations-2026-01', static function (array $d): array {
            $disposal = ['kind' => 'asset_disposal', 'date' => '2026-01-20', 'asset' => 'IM001', 'price' => '100.00'];

            return self::set(self::set($d, ['operations', 4], $disposal), ['operations', 5], $disposal);
        }, 'operations[5].asset'];
        yield 'accounting.after_exercise' => [BuildRefusalCode::AfterExercise, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], [
            'kind' => 'loan', 'date' => '2026-01-20', 'code' => 'E01', 'label' => 'Prêt du pétrin', 'bank' => '512110', 'capital' => '10000.00', 'rate' => '3.5', 'months' => 60, 'first_due_on' => '2027-02-20',
        ]), 'operations[4].first_due_on'];
        yield 'accounting.allocation' => [BuildRefusalCode::Allocation, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], ['kind' => 'allocation', 'date' => '2026-01-20', 'dividends' => '50000.00']), 'operations[4]'];
        yield 'accounting.discount' => [BuildRefusalCode::Discount, 'operations-2026-01', static fn (array $d): array => self::set(self::set($d, ['operations', 2, 'amount'], '100.00'), ['operations', 2, 'discount'], '2'), 'operations[2].discount'];
        yield 'accounting.no_advance' => [BuildRefusalCode::NoAdvance, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 2, 'advances'], true), 'operations[2].advances'];
        yield 'accounting.not_computed' => [BuildRefusalCode::NotComputed, 'operations-2026-01', static fn (array $d): array => self::set($d, ['operations', 4], ['kind' => 'dividends_paid', 'date' => '2026-01-20', 'bank' => '512110']), 'operations[4]'];
        yield 'door.third_party' => [BuildRefusalCode::DoorThirdParty, 'societe', static fn (array $d): array => self::set($d, ['third_parties', 0, 'account'], '601000'), 'third_parties[0].account'];
        yield 'door.article' => [BuildRefusalCode::DoorArticle, 'societe', static fn (array $d): array => self::set($d, ['articles', 0, 'account'], '601000'), 'articles[0].account'];
        yield 'door.fixed_asset' => [BuildRefusalCode::DoorFixedAsset, 'ouverture', static fn (array $d): array => self::set($d, ['fixed_assets', 0, 'in_service_on'], '2023-02-01'), 'fixed_assets[0].in_service_on'];
        yield 'door.subscription' => [BuildRefusalCode::DoorSubscription, 'ouverture', static fn (array $d): array => self::set($d, ['subscriptions'], [['pattern' => 'LOC-PETRIN'] + $subscription]), 'subscriptions[0].pattern'];
        // A stock line for an article whose stock is not followed; a line on 401000 (a collective) without its supplier.
        yield 'door.stock' => [BuildRefusalCode::DoorStock, 'ouverture', static fn (array $d): array => self::set($d, ['stock', 0, 'article'], 'PAIN'), 'stock[0].article'];
        yield 'door.opening' => [BuildRefusalCode::DoorOpening, 'ouverture', static fn (array $d): array => self::set($d, ['opening', 'lines', 4], ['account' => '419000', 'credit' => '100.00']), 'opening.lines[4].third_party'];
        yield 'door.invoice' => [BuildRefusalCode::DoorInvoice, 'operations-2026-01', static function (array $d): array {
            $line = $d['operations'][0]['lines'][0];
            unset($line['designation']);

            return self::set($d, ['operations', 0, 'lines', 0], $line);
        }, 'operations[0].lines[0].designation'];

        yield 'payroll.settings' => [BuildRefusalCode::PayrollSettings, 'ouverture', static fn (array $d): array => self::set($d, ['payroll', 'establishment', 'monthly_hours'], '400'), 'payroll.establishment.monthly_hours'];
        yield 'payroll.employee' => [BuildRefusalCode::PayrollEmployee, 'ouverture', static fn (array $d): array => self::set($d, ['employees', 1, 'terms', 0, 'hours'], '200'), 'employees[1].terms[0].hours'];
        yield 'payroll.exit' => [BuildRefusalCode::PayrollExit, 'paie-2026-02', static fn (array $d): array => self::set($d, ['exits'], [['number' => 'S002', 'reason' => 'fixed_term_end', 'exit_on' => '2026-02-27']]), 'exits[0].reason'];
        // S002 left on 31/01/2026: February pays her no day.
        yield 'payroll.not_employed' => [BuildRefusalCode::NotEmployed, 'paie-2026-02', static function (array $d): array {
            unset($d['terms']);

            return $d;
        }, 'months[0].elements.S002', null, null, ['paie-2026-01' => static fn (array $d): array => self::set($d, ['exits'], [['number' => 'S002', 'reason' => 'resignation', 'notified_on' => '2026-01-05', 'exit_on' => '2026-01-31']])]];
        yield 'payroll.card' => [BuildRefusalCode::PayrollCard, 'paie-2026-01', static fn (array $d): array => self::set($d, ['months', 0, 'elements', 'S002', 'quantity'], ['1000' => '4']), 'months[0].elements.S002.quantity.1000'];
        // 30 days of unpaid absence in a February of 28: the card's rule (0 to 31) lets it through, the engine does not.
        yield 'payroll.card (a public holiday the agreement does not guarantee)' => [BuildRefusalCode::PayrollCard, 'paie-2026-01', static fn (array $d): array => self::set($d, ['months', 0, 'elements', 'S002', 'public_holidays'], ['2026-01-01' => 'worked_paid']), 'months[0].elements.S002.public_holidays.2026-01-01'];
        yield 'payroll.calculation' => [BuildRefusalCode::PayrollCalculation, 'paie-2026-02', static fn (array $d): array => self::set($d, ['months', 0, 'elements', 'S001', 'unpaid_days'], '30'), 'months[0].elements.S001'];
        // 900,00 € for 104 hours: 8,65 € an hour, under the SMIC of February 2026.
        yield 'payroll.controls' => [BuildRefusalCode::PayrollControls, 'paie-2026-02', static fn (array $d): array => self::set($d, ['terms', 0, 'salary'], '900.00'), 'months[0].elements.S002'];
        yield 'payroll.intended_fault' => [BuildRefusalCode::PayrollIntendedFault, 'paie-2026-01', static fn (array $d): array => self::set($d, ['months', 0, 'elements', 'S001', 'intended_fault'], 'mars'), 'months[0].elements.S001.intended_fault'];

        $mission = static fn (array $d, array $path, mixed $value): array => self::set($d, ['missions', 0, ...$path], $value);
        yield 'mission.date' => [BuildRefusalCode::MissionDate, 'missions', static fn (array $d): array => $mission($d, ['date'], '2026-02-27'), 'missions[0].date'];
        yield 'mission.piece_date' => [BuildRefusalCode::MissionPieceDate, 'missions', static fn (array $d): array => $mission($d, ['pieces', 1, 'date'], '2026-02-20'), 'missions[0].pieces[1].date'];
        yield 'mission.task_duplicate' => [BuildRefusalCode::TaskDuplicate, 'missions', static fn (array $d): array => $mission($d, ['tasks', 1, 'key'], 'enregistrement'), 'missions[0].tasks[1].key'];
        yield 'mission.gesture' => [BuildRefusalCode::MissionGesture, 'missions', static fn (array $d): array => $mission($d, ['answer'], [['gesture' => 'close'], ...$d['missions'][0]['answer']]), 'missions[0].answer[0]'];
        // The right account of the expense line is the answer's, 601100: an error must differ from it.
        yield 'mission.error_target' => [BuildRefusalCode::ErrorTarget, 'missions', static fn (array $d): array => $mission($d, ['pieces', 0, 'errors', 0, 'wrong'], '601100'), 'missions[0].pieces[0].errors[0]'];
        yield 'mission.marker' => [BuildRefusalCode::Marker, 'missions', static fn (array $d): array => $mission($d, ['statement'], 'Réglez la facture {{achat:F0001:MV-26-9999:ttc}}.'), 'missions[0].statement'];
        // February's return is left to the student (`end_state.vat_left`): no VAT to pay is read there.
        yield 'mission.marker (TVA laissée à faire)' => [BuildRefusalCode::Marker, 'missions', static fn (array $d): array => $mission($d, ['statement'], 'La TVA de février à payer : {{tva:2026-02:a_payer}} €.'), 'missions[0].statement'];
        yield 'mission.query' => [BuildRefusalCode::MissionQuery, 'missions', static fn (array $d): array => $mission($d, ['tasks', 2], ['key' => 'requete', 'title' => 'Interroger la base', 'instruction' => 'Listez les factures du mois.', 'check' => 'query']), 'missions[0].tasks[2]'];
        // A card of February left wrong (under the SMIC) for a mission no chunk `missions` carries.
        yield 'mission.intended_fault' => [BuildRefusalCode::IntendedFaultUnknown, 'missions', $same, 'missions', null, null, ['paie-2026-02' => static fn (array $d): array => self::set(self::set($d, ['terms', 0, 'salary'], '900.00'), ['months', 0, 'elements', 'S002', 'intended_fault'], 'smic')]];
    }

    /**
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $change
     * @param ?list<string>                                                $before  the chunks accepted, by default those before it
     * @param array<string, \Closure(array<array-key, mixed>): array<array-key, mixed>> $changed an accepted chunk changed, by its file
     */
    #[DataProvider('refusals')]
    public function testEachCodeIsRefused(BuildRefusalCode $code, string $file, \Closure $change, string $path, ?array $before = null, ?int $received = null, array $changed = []): void
    {
        $before ??= \array_slice(self::ORDER, 0, (int) array_search($file, self::ORDER, true));
        $accepted = array_map(static fn (string $chunk): BuildDocument => isset($changed[$chunk]) ? BuildDocumentReader::fromData($changed[$chunk](self::data($chunk))) : BuildDocumentReader::read(self::text($chunk)), $before);
        $document = $change(self::data($file));

        $result = (new BuildValidator())->validate($document, self::references()->withConstruction($accepted, $received ?? \count($accepted)));

        self::assertFalse($result->isAccepted());
        $refusal = $result->refusal ?? throw new \LogicException('Refused.');
        self::assertSame($code, $refusal->code, $refusal->message);
        self::assertSame($path, $refusal->path, $refusal->message);
        self::assertNotSame('', $refusal->message);
        self::assertNotSame('', $refusal->fix);
    }

    public function testEveryCodeOfFamiliesTwoToSevenHasItsCase(): void
    {
        $codes = array_values(array_filter(array_map(static fn (BuildRefusalCode $code): string => $code->value, BuildRefusalCode::cases()), static fn (string $code): bool => !str_starts_with($code, 'shape.')));

        // A second case of a code is named « code (what it shows) ».
        $cases = array_values(array_unique(array_map(static fn (string $case): string => (string) preg_replace('/ \(.+\)$/', '', $case), array_keys(iterator_to_array(self::refusals())))));

        self::assertEqualsCanonicalizing($codes, $cases);
    }

    public function testARefusalNamesItsChunkAndWritesNothing(): void
    {
        $accepted = self::accepted(['societe', 'ouverture', 'scenario']);
        $document = self::set(self::data('operations-2026-01'), ['operations', 0, 'supplier'], 'F0099');

        $refusal = (new BuildValidator())->validate($document, self::references()->withConstruction($accepted, 3))->refusal;

        self::assertNotNull($refusal);
        self::assertSame([
            'refused' => [
                'chunk' => 'operations 2026-01',
                'path' => 'operations[0].supplier',
                'code' => 'ref.third_party_unknown',
                'message' => 'Aucun tiers « F0099 » dans la société.',
                'fix' => 'Désigne un tiers de `third_parties`, par son code.',
            ],
            'written' => 'rien : le morceau est refusé entier, les contrôles suivants ne sont pas faits',
        ], $refusal->toArray());
    }

    public function testTheShapeIsRefusedFirst(): void
    {
        $refusal = (new BuildValidator())->validate('{"format": "peyra-dossier/1", "chunk": "operations", "period": ', self::references())->refusal;

        self::assertNotNull($refusal);
        self::assertSame(BuildRefusalCode::Json, $refusal->code);
        self::assertSame('morceau', $refusal->chunk);
    }

    public function testTheLabelOfAChunk(): void
    {
        self::assertSame('societe', BuildRefusal::label(['chunk' => 'societe']));
        self::assertSame('paie 2026-01 à 2026-03', BuildRefusal::label(['chunk' => 'paie', 'period' => ['from' => '2026-01-01', 'to' => '2026-03-31']]));
        self::assertSame('operations 2026-02', BuildRefusal::label('{"chunk": "operations", "period": {"from": "2026-02-01", "to": "2026-02-28"}}'));
        self::assertSame('morceau', BuildRefusal::label(42));
    }

    private static function preview(string $file): BuildPreview
    {
        $accepted = self::accepted(\array_slice(self::ORDER, 0, (int) array_search($file, self::ORDER, true)));
        $result = (new BuildValidator())->validate(self::text($file), self::references()->withConstruction($accepted, \count($accepted)));

        return $result->preview ?? throw new \LogicException($file.' : '.json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE));
    }

    private static function references(): BuildReferences
    {
        return new BuildReferences(
            [['from' => new \DateTimeImmutable('2026-01-01'), 'accounts' => self::ACCOUNTS], ['from' => null, 'accounts' => self::ACCOUNTS]],
            [2025, 2026],
            ['3222' => ['N1', 'N2']],
            ['A1.1', 'A1.2'],
            ['1000', '3000'],
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            self::regulatoryAt(...),
            payrollPlan: self::plan(),
        );
    }

    /** @return array{bodies: array<string, string>, items: list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>} the standard plan de paie, read once */
    private static function plan(): array
    {
        /** @var ?array{bodies: array<string, string>, items: list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>} $plan */
        static $plan = null;

        return $plan ??= PayrollPlanFile::readStandard(__DIR__.'/../../../../../fixtures/payroll/standard-plan.yaml');
    }

    /** The regulatory values of the repository's millésimes, read once per day. */
    private static function regulatoryAt(\DateTimeImmutable $day): RegulatorySnapshot
    {
        /** @var array<string, RegulatorySnapshot> $snapshots */
        static $snapshots = [];

        return $snapshots[$day->format('Y-m-d')] ??= self::regulatoryOn($day->format('Y-m-d'));
    }

    /**
     * @param list<string> $files
     *
     * @return list<BuildDocument>
     */
    private static function accepted(array $files): array
    {
        return array_map(static fn (string $file): BuildDocument => BuildDocumentReader::read(self::text($file)), $files);
    }

    private static function text(string $file): string
    {
        return (string) file_get_contents(self::MINI.$file.'.json');
    }

    /** @return array<array-key, mixed> */
    private static function data(string $file): array
    {
        $data = json_decode(self::text($file), true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($data) ? $data : throw new \LogicException('An object.');
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<int|string>        $path
     *
     * @return array<array-key, mixed>
     */
    private static function set(array $data, array $path, mixed $value): array
    {
        $key = array_shift($path);
        if (null === $key) {
            return $data;
        }
        if ([] === $path) {
            $data[$key] = $value;

            return $data;
        }
        $child = $data[$key] ?? [];
        $data[$key] = self::set(\is_array($child) ? $child : [], $path, $value);

        return $data;
    }
}
