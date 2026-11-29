<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Liasse;

use App\Service\Assets\Statement\StatementRow;
use App\Service\Closing\Statements\AccountAmount;
use App\Service\Closing\Statements\AccountMovement;
use App\Service\Closing\Statements\FinancialStatements;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Shared\Money;
use App\Service\Tax\Liasse\LiasseAnnexFeed;
use App\Service\Tax\Liasse\LiasseCalculator;
use App\Service\Tax\Liasse\LiasseCheck;
use App\Service\Tax\Liasse\LiasseControlRule;
use App\Service\Tax\Liasse\LiasseDisposal;
use App\Service\Tax\Liasse\LiasseFeed;
use App\Service\Tax\Liasse\LiasseForms;
use App\Service\Tax\Liasse\LiasseMappings;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/**
 * The annexed tables of the tax return (step 3.7c), pure, on the millésimes and correspondences of the
 * repository: the 2054 to 2057 and the 2059-A as forms, their feed from a register, movements, a trial
 * balance and a disposal written by hand - every expected figure worked out apart -, and the controls
 * between the tables with their rounding tolerance.
 */
final class LiasseAnnexTest extends TestCase
{
    use VatFixture;

    public function testTheAnnexedFormsOfBothMillesimes(): void
    {
        foreach (['2025-12-31', '2026-12-31'] as $day) {
            $forms = LiasseForms::of(self::regulatoryOn($day), [['key' => 'I03', 'label' => 'Scie, acquise le 12/03/2021']]);

            self::assertSame(['2050', '2051', '2052', '2053', '2054', '2055', '2056', '2057', '2059a'], array_map(static fn ($form): string => $form->key, $forms->forms));
            // 2054: the closing gross value is worked out, start + increases − decreases.
            self::assertSame(['LB', 'LC', 'LD', '-IW', '-MS'], $forms->sums()['MT']);
            self::assertSame(['D0', 'LW', 'NH', 'NK'], $forms->sums()['0L']);
            self::assertSame(['CY', 'EL', '-EM'], $forms->sums()['EN']);
            self::assertSame(['3Z', '5Z', '7B'], $forms->sums()['7C']);
            self::assertNotContains('D3', $forms->sums()['3Z'], 'The « dont » line stays out of the total.');
            self::assertContains('VU', $forms->enteredCodes(), 'The 2057 prints no case per line at one year: its total is fed.');
            // The 2059-A: a line per disposal, its cases named after the asset.
            self::assertSame(['2059A-I03-origin', '-2059A-I03-tax_free', '-2059A-I03-other'], $forms->sums()['2059A-I03-residual']);
            self::assertSame(['2059A-I03-price'], $forms->sums()['2059A-price']);
            self::assertSame('Scie, acquise le 12/03/2021', $forms->form('2059a')?->lines()[0]->label);
            self::assertCount(3, $forms->empty2059);
            self::assertSame(['fixed_assets', 'depreciation', 'regulated_provisions', 'risk_provisions', 'provision_dotations', 'provision_reversals', 'derogatory', 'receivables', 'debts', 'disposals'], array_slice(array_map(static fn ($rule): string => $rule->key, $forms->controls), 4));
        }
        self::assertSame([['key' => 'I03', 'label' => 'Élément I03']], LiasseForms::disposalsIn(['2059A-I03-price' => 1200, '2059A-price' => 1200, 'DA' => 10]));
    }

    public function testTheAnnexFedFromTheRegisterTheMovementsAndTheBooks(): void
    {
        $mapping = (new LiasseMappings(\dirname(__DIR__, 4).'/fixtures/accounting/liasse'))->for('pcg-2026') ?? throw new \LogicException('pcg-2026');
        $layout = (new StatementLayouts(\dirname(__DIR__, 4).'/fixtures/accounting/financial-statements'))->for('pcg-2026') ?? throw new \LogicException('pcg-2026');
        $annex = $mapping->annex ?? throw new \LogicException('annex');
        $forms = LiasseForms::of(self::regulatoryOn('2026-12-31'), [['key' => 'I03', 'label' => 'Scie']]);
        $m = static fn (int $cents): Money => Money::cents($cents);
        $zero = Money::zero();

        $register = [
            // Office equipment kept: 3 000,40 at the start, depreciated 600,30 then 300,04.
            new StatementRow('I01', 'Ordinateurs', '218300', $m(300_040), $zero, $zero, $m(60_030), $m(30_004), $zero, $zero, $zero, $zero),
            // A van bought in the exercise: 12 000,00, depreciated 1 000,50.
            new StatementRow('I02', 'Fourgon', '218200', $zero, $m(1_200_000), $zero, $zero, $m(100_050), $zero, $zero, $zero, $zero),
            // A saw sold: 5 000 at the start, 4 000 depreciated, 250 more, all written back.
            new StatementRow('I03', 'Scie', '215400', $m(500_000), $zero, $m(500_000), $m(400_000), $m(25_000), $m(425_000), $zero, $zero, $zero),
        ];
        $movements = [
            // Dérogatoire: 300 credit at the start, 150 more, 50 written back.
            new AccountMovement('145000', $m(-30_000), $m(5_000), $m(15_000)),
            // Doubtful debts: 1 000 at the start, 200 more, the 1 000 written back.
            new AccountMovement('491000', $m(-100_000), $m(100_000), $m(20_000)),
            // A dispute: 2 500,50 provided in the exercise.
            new AccountMovement('151100', $zero, $zero, $m(250_050)),
            // A loan: 10 000 borrowed, 3 000 repaid.
            new AccountMovement('164000', $zero, $m(300_000), $m(1_000_000)),
        ];
        $report = FinancialStatements::compute($layout, [
            new AccountAmount('681500', 'Dotations aux provisions', $m(250_050)),
            new AccountAmount('681740', 'Dotations dépréciation des créances', $m(20_000)),
            new AccountAmount('687250', 'Dotations aux amortissements dérogatoires', $m(15_000)),
            new AccountAmount('781740', 'Reprises dépréciation des créances', $m(-100_000)),
            new AccountAmount('787250', 'Reprises amortissements dérogatoires', $m(-5_000)),
            new AccountAmount('411000', 'Clients', $m(240_050)),
            new AccountAmount('416000', 'Clients douteux', $m(50_000)),
            new AccountAmount('445660', 'TVA déductible', $m(30_000)),
            new AccountAmount('486000', 'Charges constatées d’avance', $m(12_000)),
            new AccountAmount('275000', 'Dépôts et cautionnements', $m(80_000)),
            new AccountAmount('401000', 'Fournisseurs', $m(-120_055)),
            new AccountAmount('164000', 'Emprunt', $m(-700_000)),
            new AccountAmount('421000', 'Personnel', $m(-90_000)),
        ]);
        $disposals = [new LiasseDisposal('I03', 'Scie', '215400', $m(500_000), $m(437_040), $m(120_049))];

        $feed = LiasseAnnexFeed::compute($annex, $register, $disposals, $movements, $report, ['164000' => $m(150_000)]);
        self::assertSame([], $feed->unmapped);
        $values = LiasseCalculator::complete($forms, $feed->values);

        // 2054: office equipment 3 000 kept; the van 12 000 acquired; the saw 5 000 out.
        self::assertSame([3000, 3000, 12000, 12000, 5000, 5000, 0], [$values['LB'], $values['MT'], $values['LA'], $values['MQ'], $values['KS'], $values['MJ'], $values['MK']]);
        self::assertSame([8000, 12000, 5000, 15000], [$values['0G'], $values['0J'], $values['0K'], $values['0L']]);
        // 2055: 600 + 300 = 900 on the office equipment; 1 000,50 rounds to 1 001; the saw 4 000 + 250 − 4 250.
        self::assertSame([600, 300, 900, 1001, 4000, 250, 4250, 0], [$values['QL'], $values['QM'], $values['QO'], $values['QI'], $values['PZ'], $values['QA'], $values['QB'], $values['QC']]);
        self::assertSame([4600, 1551, 4250, 1901], [$values['0N'], $values['0P'], $values['0Q'], $values['0R']]);
        // 2055 cadre B and 2056: the dérogatoire 300 + 150 − 50 = 400; doubtful debts 1 000 + 200 − 1 000 = 200;
        // the dispute 2 500,50 → 2 501.
        self::assertSame([150, 50, 100], [$values['NW'], $values['NY'], $values['NZ']]);
        self::assertSame([300, 150, 50, 400, 400], [$values['3X'], $values['TM'], $values['TN'], $values['TO'], $values['TU']]);
        self::assertSame([1000, 200, 1000, 200, 200], [$values['6T'], $values['6U'], $values['6V'], $values['6W'], $values['UA']]);
        self::assertSame([2501, 2501], [$values['4B'], $values['TX']]);
        // Totals: dotations 150 + 2 501 + 200, reversals 50 + 1 000, at the end 400 + 2 501 + 200.
        self::assertSame([2851, 1050, 3101], [$values['UB'], $values['UC'], $values['UD']]);
        // « Dont »: 2 500,50 + 200 → 2 701 d'exploitation; 150 exceptionnelles; reversals 1 000 and 50.
        self::assertSame([2701, 150, 1000, 50], [$values['UE'], $values['UJ'], $values['UF'], $values['UK']]);
        // 2057: receivables 2 400,50 → 2 401, 500, 300, 120 at one year at most (3 320,50 → 3 321), the deposit 800 beyond.
        self::assertSame([2401, 500, 300, 120, 800, 0, 800], [$values['UX'], $values['VA'], $values['VB'], $values['VS'], $values['UT'], $values['UV'], $values['UW']]);
        self::assertSame([4121, 3321, 800], [$values['VT'], $values['VU'], $values['VV']]);
        // Debts: suppliers 1 200,55 → 1 201, the loan 7 000 (1 500 within the year), staff 900; at one year 3 600,55 → 3 601.
        self::assertSame([1201, 7000, 900, 9101, 3601], [$values['8B'], $values['VH'], $values['8C'], $values['VY'], $values['VZ']]);
        self::assertSame([10000, 3000], [$values['VJ'], $values['VK']]);
        // 2059-A: cost 5 000, depreciation and dérogatoire 4 370,40 → 4 370, residual 630, price 1 200,49 → 1 200, gain 570, short term.
        self::assertSame([5000, 0, 4370, 630, 1200, 570, 570], [$values['2059A-I03-origin'], $values['2059A-I03-tax_free'], $values['2059A-I03-other'], $values['2059A-I03-residual'], $values['2059A-I03-price'], $values['2059A-I03-global'], $values['2059A-I03-short']]);
        self::assertSame([1200, 570], [$values['2059A-price'], $values['2059A-short']]);
        self::assertSame(['218300'], array_map(static fn ($source): string => $source->number, $feed->sources['QM']));

        // Within the whole return, the annex's controls on these figures.
        $checks = [];
        foreach (LiasseCalculator::checks($forms, $values) as $check) {
            $checks[$check->rule->key] = $check->holds();
        }
        self::assertTrue($checks['provision_dotations'] && $checks['provision_reversals'] && $checks['derogatory']);
    }

    public function testTheAnnexJoinsTheFeedOfTheWholeReturn(): void
    {
        $mapping = (new LiasseMappings(\dirname(__DIR__, 4).'/fixtures/accounting/liasse'))->for('pcg-2025') ?? throw new \LogicException('pcg-2025');
        $layout = (new StatementLayouts(\dirname(__DIR__, 4).'/fixtures/accounting/financial-statements'))->for('pcg-2025') ?? throw new \LogicException('pcg-2025');
        $forms = LiasseForms::of(self::regulatoryOn('2025-12-31'));
        // Office equipment 3 000 bought in the exercise, depreciated 600; suppliers 3 000; the dotation 600 and capital make it balance.
        $report = FinancialStatements::compute($layout, [
            new AccountAmount('218300', 'Matériel de bureau', Money::cents(300_000)),
            new AccountAmount('281830', 'Amortissement', Money::cents(-60_000)),
            new AccountAmount('404000', 'Fournisseurs d’immobilisations', Money::cents(-300_000)),
            new AccountAmount('681120', 'Dotations aux amortissements', Money::cents(60_000)),
        ]);
        $annex = LiasseAnnexFeed::compute($mapping->annex ?? throw new \LogicException('annex'), [
            new StatementRow('I01', 'Ordinateurs', '218300', Money::zero(), Money::cents(300_000), Money::zero(), Money::zero(), Money::cents(60_000), Money::zero(), Money::zero(), Money::zero(), Money::zero()),
        ], [], [], $report, []);
        $feed = LiasseFeed::compute($forms, $mapping, $report, $annex);
        $values = LiasseCalculator::complete($forms, $feed->values);

        // The register and the balance sheet agree: 3 000 gross (BJ, 0L), 600 depreciated (1A, 0R); the debt on fixed assets in the 2057.
        self::assertSame([3000, 3000, 600, 600, 3000, 3000], [$values['BJ'], $values['0L'], $values['1A'], $values['0R'], $values['8J'], $values['VY']]);
        $checks = [];
        foreach (LiasseCalculator::checks($forms, $values) as $check) {
            $checks[$check->rule->key] = $check->holds();
        }
        self::assertSame(['fixed_assets' => true, 'depreciation' => true, 'debts' => true], array_intersect_key($checks, ['fixed_assets' => 0, 'depreciation' => 0, 'debts' => 0]));
    }

    public function testAControlAdmitsItsRoundingTolerance(): void
    {
        $rule = new LiasseControlRule('fixed_assets', 'Immobilisations', ['0L'], ['BJ'], false, 5);

        self::assertTrue((new LiasseCheck($rule, 15_000, 15_005))->holds());
        self::assertTrue((new LiasseCheck($rule, 15_005, 15_000))->holds());
        self::assertFalse((new LiasseCheck($rule, 15_000, 15_006))->holds());
        self::assertFalse((new LiasseCheck(new LiasseControlRule('balance', 'Bilan', ['CO'], ['EE'], true), 1, 0))->holds(), 'The balance sheet admits no gap.');
    }
}
