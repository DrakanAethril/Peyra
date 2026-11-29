<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Liasse;

use App\Service\Closing\Statements\AccountAmount;
use App\Service\Closing\Statements\FinancialStatements;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Shared\Money;
use App\Service\Tax\Liasse\LiasseCalculator;
use App\Service\Tax\Liasse\LiasseFeed;
use App\Service\Tax\Liasse\LiasseFilingControls;
use App\Service\Tax\Liasse\LiasseForms;
use App\Service\Tax\Liasse\LiasseMappings;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/**
 * The tax return's pure rules (step 3.7b) on the millésimes and correspondences of the repository, every
 * expected figure worked out by hand: the forms and their totals, the feed from a trial balance written
 * by hand with its rounding to the euro, the coherence controls and what the portal refuses.
 */
final class LiasseTest extends TestCase
{
    use VatFixture;

    public function testTheFormsOfBothMillesimes(): void
    {
        foreach (['2025-12-31', '2026-12-31'] as $day) {
            $forms = LiasseForms::of(self::regulatoryOn($day));
            self::assertSame(['2050', '2051', '2052', '2053'], \array_slice(array_map(static fn ($form): string => $form->key, $forms->forms), 0, 4));
            self::assertSame(['CO', '1A', 'EE', 'DI', 'HN', 'HK'], [$forms->role('assets_gross'), $forms->role('assets_depreciation'), $forms->role('liabilities'), $forms->role('balance_sheet_result'), $forms->role('net_result'), $forms->role('profit_tax')]);
            self::assertSame(['AA', 'BJ', 'CJ', 'CW', 'CM', 'CN'], $forms->sums()['CO']);
            self::assertSame(['HL', '-HM'], $forms->sums()['HN']);
            self::assertContains('FA', $forms->enteredCodes());
            self::assertNotContains('FC', $forms->enteredCodes(), 'A total is never entered.');
            self::assertSame(['balance', 'result', 'fiscal_result', 'profit_tax'], \array_slice(array_map(static fn ($rule): string => $rule->key, $forms->controls), 0, 4));
            self::assertSame(['normal', 'reduced', 'loss'], array_keys($forms->result2065));
            self::assertSame('Bénéfice imposable au taux de 15 %', $forms->result2065['reduced']);
        }
    }

    public function testTheTotalsChainAcrossTheForms(): void
    {
        $forms = LiasseForms::of(self::regulatoryOn('2026-12-31'));
        // Sales of goods 1 000 in France and 500 abroad; services 2 000; purchases 800, external charges 300, interest 50, tax 100.
        $values = LiasseCalculator::complete($forms, ['FA' => 1000, 'FB' => 500, 'FG' => 2000, 'FU' => 800, 'FW' => 300, 'GR' => 50, 'HK' => 100]);

        self::assertSame(1500, $values['FC']);
        self::assertSame([3000, 500, 3500], [$values['FJ'], $values['FK'], $values['FL']]);
        self::assertSame(3500, $values['FR']);
        self::assertSame(1100, $values['GF']);
        self::assertSame(2400, $values['GG']);
        self::assertSame(-50, $values['GV']);
        self::assertSame(2350, $values['GW']);
        // Products 3 500; charges 1 100 + 50 + 100 = 1 250; the result 2 250.
        self::assertSame([3500, 1250, 2250], [$values['HL'], $values['HM'], $values['HN']]);
        self::assertSame(0, $values['EE']);
        self::assertSame(0, $values['FM'], 'A case nobody gave counts zero.');
    }

    public function testTheFeedFromATrialBalanceRoundedOnceToTheEuro(): void
    {
        $forms = LiasseForms::of(self::regulatoryOn('2026-12-31'));
        $mapping = (new LiasseMappings(\dirname(__DIR__, 4).'/fixtures/accounting/liasse'))->for('pcg-2026') ?? throw new \LogicException('pcg-2026');
        $layout = (new StatementLayouts(\dirname(__DIR__, 4).'/fixtures/accounting/financial-statements'))->for('pcg-2026') ?? throw new \LogicException('pcg-2026');
        // A trial balance that sums to zero; the result is 600 040 − (60 060 + 379 930) = 160 050 cents, 1 600,50 €.
        $report = FinancialStatements::compute($layout, [
            new AccountAmount('101300', 'Capital', Money::cents(-1_000_000)),
            new AccountAmount('218300', 'Matériel de bureau', Money::cents(300_040)),
            new AccountAmount('281830', 'Amortissement du matériel de bureau', Money::cents(-60_030)),
            new AccountAmount('411000', 'Clients', Money::cents(240_050)),
            new AccountAmount('512000', 'Banque', Money::cents(800_045)),
            new AccountAmount('401000', 'Fournisseurs', Money::cents(-120_055)),
            new AccountAmount('701000', 'Ventes de produits finis', Money::cents(-100_000)),
            new AccountAmount('706000', 'Prestations de services', Money::cents(-500_040)),
            new AccountAmount('606100', 'Fournitures', Money::cents(60_060)),
            new AccountAmount('641100', 'Salaires', Money::cents(379_930)),
        ]);
        $feed = LiasseFeed::compute($forms, $mapping, $report);

        // Each case rounded half up: 3 000,40 → 3 000; 600,30 → 600; 2 400,50 → 2 401; 8 000,45 → 8 000; 1 200,55 → 1 201;
        // 5 000,40 → 5 000; 600,60 → 601; 3 799,30 → 3 799; the result post 1 600,50 → 1 601.
        self::assertSame([10000, 3000, 600, 8000, 1201, 1601, 1000, 5000, 601, 3799], [$feed->values['DA'], $feed->values['AT'], $feed->values['AU'], $feed->values['CF'], $feed->values['DX'], $feed->values['DI'], $feed->values['FD'], $feed->values['FG'], $feed->values['FW'], $feed->values['FY']]);
        // Rounded, the lines give 6 000 − 4 400 = 1 600 for the books' 1 601: one euro to « Autres produits ».
        // The balance sheet then shows assets 3 000 − 600 + 2 401 + 8 000 = 12 801 against 10 000 + 1 601 + 1 201 = 12 802
        // liabilities, balanced in cents: one euro to « Autres créances ».
        self::assertSame(['FQ' => 1, 'BZ' => 1], $feed->rounding);
        self::assertSame(2402, $feed->values['BX'] + $feed->values['BZ']);
        self::assertSame([], $feed->unmapped);
        self::assertSame(['706000'], array_map(static fn ($source): string => $source->number, $feed->sources['FG']));

        $values = LiasseCalculator::complete($forms, $feed->values + ['WA' => 1601, 'WS' => 0, 'I7' => 0]);
        self::assertSame([13402, 600, 12802], [$values['CO'], $values['1A'], $values['EE']]);
        self::assertSame([6000, 6001, 4400, 1601], [$values['FL'], $values['FR'], $values['GF'], $values['HN']]);
        // The controls of the 2050 to 2053 (the annexed tables, fed apart, are LiasseAnnexTest's).
        foreach (\array_slice(LiasseCalculator::checks($forms, $values), 0, 4) as $check) {
            self::assertTrue($check->holds(), $check->rule->key);
        }
    }

    public function testTheControlsAndWhatThePortalRefuses(): void
    {
        $forms = LiasseForms::of(self::regulatoryOn('2026-12-31'));
        // Assets 5 000, liabilities 4 900 (capital 4 000, result 900); the income statement says 1 000, the 2058-A 950, the tax 0 / 200.
        $values = LiasseCalculator::complete($forms, ['AN' => 5000, 'DA' => 4000, 'DI' => 900, 'FG' => 1200, 'HK' => 200, 'WA' => 950, 'I7' => 0]);
        $checks = [];
        foreach (\array_slice(LiasseCalculator::checks($forms, $values), 0, 4) as $check) {
            $checks[$check->rule->key] = [$check->left, $check->right, $check->holds()];
        }
        self::assertSame(['balance' => [5000, 4900, false], 'result' => [1000, 900, false], 'fiscal_result' => [950, 1000, false], 'profit_tax' => [0, 200, false]], $checks);

        $end = new \DateTimeImmutable('2026-12-31');
        $early = LiasseFilingControls::check($forms, $values, $end, $end);
        self::assertSame(['LIA-E01', 'LIA-E02', 'LIA-E02'], array_map(static fn ($fault): string => $fault->code, $early));
        self::assertStringContainsString('à partir du 01/01/2027', $early[0]->motive);
        self::assertStringContainsString("5\u{202F}000 € d’un côté, 4\u{202F}900 € de l’autre", $early[1]->motive);

        $fine = LiasseCalculator::complete($forms, ['AN' => 5000, 'DA' => 4000, 'DI' => 1000, 'FG' => 1200, 'HK' => 200]);
        self::assertSame([], LiasseFilingControls::check($forms, $fine, $end, new \DateTimeImmutable('2027-04-30')), 'Only the portal\'s controls: the 2058-A\'s are Peyra\'s.');
    }
}
