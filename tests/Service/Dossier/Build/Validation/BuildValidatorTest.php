<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Build\Validation\BuildValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The validator's families 2 to 4 (conception § 17.4.2, step 10.3), on primitives: the corpus `mini` is accepted chunk
 * by chunk, and each refusal code of the order, the perimeter, the references and the fictitious identifiers comes
 * from one change to one of its chunks, at the path of that change.
 */
final class BuildValidatorTest extends TestCase
{
    private const string MINI = __DIR__.'/../../../../Fixtures/Build/mini/';

    /** The corpus in the order of a construction. */
    private const array ORDER = ['societe', 'ouverture', 'scenario', 'operations-2026-01', 'paie-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'];

    /** The reference chart of the tests: the accounts `mini` names, padded to six digits, and a few others. */
    private const array ACCOUNTS = ['101300', '106100', '110000', '215400', '281540', '401000', '411000', '445660', '512000', '601000', '607000', '627000', '641100', '681120', '701000'];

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
    }

    /**
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $change
     * @param ?list<string>                                                $before the chunks accepted, by default those before it
     */
    #[DataProvider('refusals')]
    public function testEachCodeIsRefused(BuildRefusalCode $code, string $file, \Closure $change, string $path, ?array $before = null, ?int $received = null): void
    {
        $before ??= \array_slice(self::ORDER, 0, (int) array_search($file, self::ORDER, true));
        $accepted = self::accepted($before);
        $document = $change(self::data($file));

        $result = (new BuildValidator())->validate($document, self::references()->withConstruction($accepted, $received ?? \count($accepted)));

        self::assertFalse($result->isAccepted());
        $refusal = $result->refusal ?? throw new \LogicException('Refused.');
        self::assertSame($code, $refusal->code, $refusal->message);
        self::assertSame($path, $refusal->path, $refusal->message);
        self::assertNotSame('', $refusal->message);
        self::assertNotSame('', $refusal->fix);
    }

    public function testEveryCodeOfFamiliesTwoToFourHasItsCase(): void
    {
        $codes = array_values(array_filter(array_map(static fn (BuildRefusalCode $code): string => $code->value, BuildRefusalCode::cases()), static fn (string $code): bool => !str_starts_with($code, 'shape.')));

        self::assertEqualsCanonicalizing($codes, array_keys(iterator_to_array(self::refusals())));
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

    private static function references(): BuildReferences
    {
        return new BuildReferences(
            [['from' => new \DateTimeImmutable('2026-01-01'), 'accounts' => self::ACCOUNTS], ['from' => null, 'accounts' => self::ACCOUNTS]],
            [2025, 2026],
            ['3222' => ['N1', 'N2']],
            ['A1.1', 'A1.2'],
            ['1000', '3000'],
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
        );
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
