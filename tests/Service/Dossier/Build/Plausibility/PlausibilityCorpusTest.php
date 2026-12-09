<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Plausibility;

use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Plausibility\DossierPlausibility;
use App\Service\Dossier\Build\Plausibility\PlausibilityFacts;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Referential\Referential;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/**
 * The plausibility report read on the two corpora of the lot (step 10.5): each chunk validated, then the report of the
 * whole construction. The report of `mini` says only what the corpus wants it to - its flour is bought on a charge
 * account, and its opening leaves a quarter of its balance to the balancing account - and the January of Vasseur says what
 * a one-month rewrite of a year's dossier does: the New Year's Day entries, no printed pièce, thirty-five articles unused
 * in a month, the balancing account on the wrong side (DECISIONS, 10.4b).
 */
final class PlausibilityCorpusTest extends TestCase
{
    use AgreementFixture {
        AgreementFixture::withAgreement as private onDay;
    }
    use StandardPlanFixture, VatFixture {
        VatFixture::regulatoryOn insteadof StandardPlanFixture;
    }

    private const string CORPORA = __DIR__.'/../../../../Fixtures/Build/';
    private const array MINI = ['societe', 'ouverture', 'scenario', 'operations-2026-01', 'paie-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'];
    private const array VASSEUR = ['societe', 'ouverture', 'scenario', 'operations-2026-01', 'paie-2026-01', 'missions'];

    public function testTheFactsOfMiniAreTheTotalsPeyraComputed(): void
    {
        $facts = PlausibilityFacts::from(self::steps('mini', self::MINI, false));

        // 300 × 2,40 and 280 × 2,40 excluding tax; 40 × 18,50 and 42 × 19,24 (InvoiceCalculator's totals).
        self::assertSame(['2026-01' => '720.00', '2026-02' => '672.00'], self::texts($facts->revenue));
        self::assertSame(['2026-01' => '740.00', '2026-02' => '808.08'], self::texts($facts->purchases));
        // 2 200,00 + 1 250,00, S002 at 1 290,00 from February (a raise of 40,00); December is the opening's payslips.
        self::assertSame(['2025-12' => '3450.00', '2026-01' => '3450.00', '2026-02' => '3490.00'], self::texts($facts->payroll));
        self::assertSame(['2026-01', '2026-02'], $facts->coveredMonths);
        self::assertSame(59, $facts->coveredDays);
        self::assertSame(['2026-01' => 1, '2026-02' => 1], $facts->printed);
        self::assertTrue($facts->complete);
        self::assertFalse($facts->cashIsFinal);
        self::assertSame(['FARINE'], $facts->trackedArticles);
        self::assertSame(['PAIN'], $facts->movedArticles);
        self::assertSame('185.00', (string) $facts->openingStock?->toDecimal());
        self::assertSame(['P1'], $facts->missionProcesses);
        self::assertTrue($facts->missionsProcessPieces);
        // F25-0042 (15/12/2025, due 14/01/2026) settled on the due day; MV-26-0004 (06/01, 30 days end of month: 28/02) on the 27/02.
        self::assertSame([['days' => 30, 'terms' => 30]], $facts->customerDelays);
        self::assertSame([['days' => 52, 'terms' => 53]], $facts->supplierDelays);
    }

    public function testTheReportOfMiniSaysOnlyWhatTheCorpusWants(): void
    {
        $report = DossierPlausibility::report(PlausibilityFacts::from(self::steps('mini', self::MINI, false)));

        self::assertSame(['stock.no_movement', 'opening.balancing_share'], $report->codes());
        self::assertStringContainsString('FARINE', $report->signals[0]->message);
        self::assertStringContainsString(FrenchFormat::amountInEuros(Money::euros('10700.74')), $report->signals[1]->message);
        self::assertStringContainsString('au crédit 110000', $report->signals[1]->message);
    }

    public function testTheNamesOfMiniAreListedForTheAttestation(): void
    {
        $report = DossierPlausibility::report(PlausibilityFacts::from(self::steps('mini', self::MINI, false)));

        self::assertSame([
            ['kind' => 'company', 'value' => 'Boulangerie Lumen', 'path' => 'company.denomination'],
            ['kind' => 'address', 'value' => '4 rue Fictive, 42600 Montbrison', 'path' => 'company.street'],
            ['kind' => 'company', 'value' => 'Café des Arts (fictif)', 'path' => 'third_parties[0].name'],
            ['kind' => 'address', 'value' => '9 place Imaginaire, 42600 Montbrison', 'path' => 'third_parties[0].street'],
            ['kind' => 'company', 'value' => 'Minoterie du Val (fictive)', 'path' => 'third_parties[1].name'],
            ['kind' => 'address', 'value' => '1 chemin du Moulin, 42110 Feurs', 'path' => 'third_parties[1].street'],
            ['kind' => 'person', 'value' => 'Marc Fournil', 'path' => 'employees[0].last_name'],
            ['kind' => 'address', 'value' => '2 rue Fictive, 42600 Montbrison', 'path' => 'employees[0].street'],
            ['kind' => 'person', 'value' => 'Léa Comptoir', 'path' => 'employees[1].last_name'],
            ['kind' => 'address', 'value' => '7 rue Imaginaire, 42600 Montbrison', 'path' => 'employees[1].street'],
        ], $report->names);
    }

    public function testTheReportIsRecalculatedAtEveryChunk(): void
    {
        // After the opening alone: no month covered, no stock judged, the opening's balancing account already seen.
        $opening = DossierPlausibility::report(PlausibilityFacts::from(self::steps('mini', ['societe', 'ouverture'], false)));
        self::assertSame(['opening.balancing_share'], $opening->codes());

        // After January: the month is compared to its target, the exercise not yet covered.
        $january = DossierPlausibility::report(PlausibilityFacts::from(self::steps('mini', ['societe', 'ouverture', 'scenario', 'operations-2026-01', 'paie-2026-01'], false)));
        self::assertSame(['opening.balancing_share'], $january->codes());
    }

    public function testAMonthOffItsTargetIsSeenOnTheCorpus(): void
    {
        $steps = self::steps('mini', self::MINI, false, static fn (string $file, string $text): string => 'scenario' === $file ? str_replace('"revenue": "720.00"', '"revenue": "9000.00"', $text) : $text);

        $report = DossierPlausibility::report(PlausibilityFacts::from($steps));

        self::assertSame(['scenario.revenue_gap', 'stock.no_movement', 'opening.balancing_share'], $report->codes());
        self::assertSame('2026-01', $report->signals[0]->month);
    }

    public function testTheReportOfTheJanuaryOfVasseur(): void
    {
        $report = DossierPlausibility::report(PlausibilityFacts::from(self::steps('vasseur-janvier', self::VASSEUR, true)));

        // The figures hold the scenario's targets of January (no gap), no overdraft; what remains is the corpus's own. The
        // balancing (554,55 to the credit of 110000, the payroll's difference) is neither of the wrong sign nor a large share.
        self::assertSame(['calendar.holiday', 'calendar.no_printed_piece', 'stock.no_movement', 'missions.process_unworked'], $report->codes());
        self::assertStringContainsString('jeudi 1er janvier 2026', $report->signals[0]->message);
        self::assertStringContainsString('35 articles suivis', $report->signals[2]->message);
        self::assertGreaterThan(40, \count($report->names));
        self::assertContains('Scierie du Haut-Forez', array_column($report->names, 'value'));
    }

    /**
     * @param list<string>                         $files
     * @param ?\Closure(string, string): string $change the text of a file as the test wants it
     *
     * @return list<array{0: BuildDocument, 1: BuildPreview}>
     */
    private static function steps(string $corpus, array $files, bool $vasseur, ?\Closure $change = null): array
    {
        $accepted = [];
        $steps = [];
        foreach ($files as $file) {
            $text = (string) file_get_contents(self::CORPORA.$corpus.'/'.$file.'.json');
            $text = null === $change ? $text : $change($file, $text);
            $result = (new BuildValidator())->validate($text, ($vasseur ? self::vasseurReferences() : self::miniReferences())->withConstruction($accepted, \count($accepted)));
            $document = $result->document ?? throw new \LogicException($file.' : '.json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE));
            $accepted[] = $document;
            $steps[] = [$document, $result->preview ?? throw new \LogicException($file)];
        }

        return $steps;
    }

    /**
     * @param array<string, Money> $amounts
     *
     * @return array<string, string>
     */
    private static function texts(array $amounts): array
    {
        return array_map(static fn (Money $amount): string => (string) $amount->toDecimal(), $amounts);
    }

    private static function miniReferences(): BuildReferences
    {
        $accounts = ['101300', '106100', '110000', '215400', '281540', '401000', '411000', '445660', '512000', '601000', '607000', '627000', '641100', '681120', '701000'];

        return new BuildReferences(
            [['from' => new \DateTimeImmutable('2026-01-01'), 'accounts' => $accounts], ['from' => null, 'accounts' => $accounts]],
            [2025, 2026],
            ['3222' => ['N1', 'N2']],
            ['A1.1', 'A1.2'],
            ['1000', '3000'],
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            static fn (\DateTimeImmutable $day): RegulatorySnapshot => self::regulatoryOn($day->format('Y-m-d')),
            payrollPlan: PayrollPlanFile::readStandard(__DIR__.'/../../../../../fixtures/payroll/standard-plan.yaml'),
        );
    }

    /** The reference charts Peyra ships and IDCC 3222, as BuildVasseurJanuaryTest builds them. */
    private static function vasseurReferences(): BuildReferences
    {
        $charts = [];
        foreach ((new ReferenceCharts(__DIR__.'/../../../../../fixtures/pcg'))->all() as $chart) {
            $charts[] = ['from' => $chart->appliesFrom, 'accounts' => array_map(static fn ($account): string => str_pad($account->number, 6, '0'), $chart->copiedAccounts())];
        }
        $agreement = self::agreement();
        $plan = PayrollPlanFile::readStandard(__DIR__.'/../../../../../fixtures/payroll/standard-plan.yaml');

        return new BuildReferences(
            $charts,
            [2025, 2026],
            ['3222' => $agreement->getLevelCodes()],
            array_map(static fn ($activity): string => $activity->code, (new Referential(__DIR__.'/../../../../../config/referential/bts-cg.yaml'))->activities()),
            array_map(static fn (array $item): string => $item['draft']->code, $plan['items']),
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            static fn (\DateTimeImmutable $day): RegulatorySnapshot => self::onDay($day->format('Y-m-d')),
            payrollPlan: $plan,
            collectiveAgreements: ['3222' => $agreement],
        );
    }
}
