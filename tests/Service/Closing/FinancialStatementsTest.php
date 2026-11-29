<?php

declare(strict_types=1);

namespace App\Tests\Service\Closing;

use App\Service\Closing\Statements\AccountAmount;
use App\Service\Closing\Statements\AccountMovement;
use App\Service\Closing\Statements\FigurePair;
use App\Service\Closing\Statements\FinancialStatements;
use App\Service\Closing\Statements\StatementLayout;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Closing\Statements\TableRow;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The financial statements as a pure function (step 3.6), on a trial balance written by hand under the
 * PCG 2026 - every expected figure worked out apart, in the comments.
 */
final class FinancialStatementsTest extends TestCase
{
    public function testTheIncomeStatementAndItsResults(): void
    {
        $report = FinancialStatements::compute(self::layout(), self::balance());

        // Products I: sales 70 000 + services 5 000 + subsidy 1 000 = 76 000. Charges II: purchases 40 000,
        // change in stock -1 000, rent 2 000, salaries 12 000, contributions 4 000, depreciation 3 000 = 60 000.
        self::assertSame(['I' => 7_600_000, 'II' => 6_000_000, 'V' => 0, 'VI' => 60_000, 'VII' => 30_000, 'X' => 150_000], self::rubrics($report->income, ['I', 'II', 'V', 'VI', 'VII', 'X']));
        self::assertSame(-100_000, $report->post('SB')?->gross->jsonSerialize());
        // R1 16 000, R2 -600, R3 15 400, R4 300, R5 15 400 + 300 - 1 500 = 14 200 = class 7 (76 300) - class 6 (62 100).
        self::assertSame(['R1' => 1_600_000, 'R2' => -60_000, 'R3' => 1_540_000, 'R4' => 30_000, 'TP' => 7_630_000, 'TC' => 6_210_000, 'R5' => 1_420_000], self::figures($report->results));
        self::assertSame(1_420_000, $report->netResult()->amount->jsonSerialize());
        self::assertSame(7_500_000, $report->turnover->amount->jsonSerialize());
        self::assertNull($report->netResult()->previous);
    }

    public function testTheBalanceSheetBalancesAndCarriesTheResult(): void
    {
        $report = FinancialStatements::compute(self::layout(), self::balance());

        // Assets: equipment 30 000 less 6 000 = 24 000; goods 5 000, customers 8 000, VAT to deduct 500,
        // bank A 13 600 (bank B is overdrawn: a debt) - 27 100. Liabilities: capital 10 000, legal reserve
        // 1 000, result 14 200 (25 200); bank loan 20 000 + overdraft 700, suppliers 4 000, VAT due 1 200 (25 900).
        $equipment = $report->post('AJ');
        self::assertSame([3_000_000, 600_000, 2_400_000], [$equipment?->gross->jsonSerialize(), $equipment?->depreciation->jsonSerialize(), $equipment?->net()->jsonSerialize()]);
        self::assertSame(['III' => 2_400_000, 'IV' => 2_710_000], self::rubrics($report->assets, ['III', 'IV'], true));
        self::assertSame(['I' => 2_520_000, 'IV' => 2_590_000], self::rubrics($report->liabilities, ['I', 'IV']));
        self::assertSame(50_000, $report->post('BG')?->gross->jsonSerialize());
        self::assertSame(120_000, $report->post('FH')?->gross->jsonSerialize());
        self::assertSame(2_070_000, $report->post('FC')?->gross->jsonSerialize());
        self::assertSame(1_420_000, $report->post('DJ')?->gross->jsonSerialize());
        self::assertSame(FinancialStatements::RESULT_LABEL, $report->post('DJ')->accounts[0]->label);

        self::assertSame(5_110_000, $report->assetsTotal()->net()->jsonSerialize());
        self::assertSame(5_110_000, $report->liabilitiesTotal()->gross->jsonSerialize());
        self::assertTrue($report->isBalanced());
        self::assertSame($report->netResult()->amount->jsonSerialize(), $report->post('DJ')->gross->jsonSerialize());
        self::assertSame([], $report->unclassified);
    }

    public function testTheIntermediateBalancesEndOnTheResult(): void
    {
        $report = FinancialStatements::compute(self::layout(), self::balance());

        // MC 70 000 - (40 000 - 1 000) = 31 000; PE 5 000; VA 31 000 + 5 000 - 2 000 = 34 000;
        // EBE 34 000 + 1 000 - 16 000 = 19 000; REX 19 000 - 3 000 = 16 000 (R1); RCAI 15 400 (R3);
        // RX 300 (R4); RN 14 200 (R5); no gain nor loss on disposals.
        $balances = [];
        foreach ($report->intermediate as $balance) {
            $balances[$balance->balance->code] = $balance->balance->amount->jsonSerialize();
        }
        self::assertSame(['MC' => 3_100_000, 'PE' => 500_000, 'VAJ' => 3_400_000, 'EBE' => 1_900_000, 'REX' => 1_600_000, 'RCAI' => 1_540_000, 'RX' => 30_000, 'RN' => 1_420_000, 'PVMV' => 0], $balances);
        self::assertSame(-3_900_000, $report->intermediate[0]->terms[1]->amount->jsonSerialize());
    }

    public function testThePreviousExerciseIsComparedPostByPost(): void
    {
        // N-1: capital 10 000, bank 12 000, sales 5 000, purchases 3 000 - a result of 2 000.
        $previous = [self::account('101300', '-10000.00'), self::account('512100', '12000.00'), self::account('707000', '-5000.00'), self::account('607000', '3000.00')];
        $report = FinancialStatements::compute(self::layout(), self::balance(), $previous);

        self::assertTrue($report->hasPrevious);
        self::assertSame(1_200_000, $report->post('BM')?->previous?->jsonSerialize());
        self::assertSame(200_000, $report->post('DJ')?->previous?->jsonSerialize());
        self::assertSame(0, $report->post('AJ')?->previous?->jsonSerialize());
        self::assertSame(200_000, $report->netResult()->previous?->jsonSerialize());
        self::assertSame(1_200_000, $report->assetsTotal()->previous?->jsonSerialize());
        self::assertSame(1_200_000, $report->liabilitiesTotal()->previous?->jsonSerialize());
        self::assertSame(200_000, $report->intermediate[0]->balance->previous?->jsonSerialize());
        // The bank account carries both years.
        $bank = $report->post('BM')->accounts[0];
        self::assertSame(['512100', 1_360_000, 1_200_000], [$bank->number, $bank->amount->jsonSerialize(), $bank->previous?->jsonSerialize()]);
    }

    public function testAnAccountNoPostTakesIsTheBalanceSheetsGap(): void
    {
        // 250,00 left on a suspense account, against the supplier: the assets lack it.
        $balance = [...self::balance(), self::account('471000', '250.00'), self::account('401100', '-250.00')];
        $report = FinancialStatements::compute(self::layout(), $balance);

        self::assertSame(['471000'], array_map(static fn (AccountAmount $account): string => $account->number, $report->unclassified));
        self::assertFalse($report->isBalanced());
        self::assertSame(-25_000, $report->gap()->jsonSerialize());
    }

    public function testTheTablesOfTheAnnexe(): void
    {
        // Provisions for risks: 1 000 opened, 500 provided, 200 written back; customers' impairment: 300.
        $rows = FinancialStatements::provisions(self::layout(), [
            new AccountMovement('151100', Money::euros('-1000.00'), Money::euros('200.00'), Money::euros('500.00')),
            new AccountMovement('491000', Money::zero(), Money::zero(), Money::euros('300.00')),
            new AccountMovement('512100', Money::euros('5000.00'), Money::euros('100.00'), Money::zero()),
        ]);
        self::assertSame([
            ['Provisions pour risques et charges', [100_000, 50_000, 20_000, 130_000]],
            ['Dépréciations des comptes de tiers', [0, 30_000, 0, 30_000]],
            ['Total', [100_000, 80_000, 20_000, 160_000]],
        ], self::rows($rows));

        // Receivables: customers 8 000 and VAT 500, at one year at most. Debts: the loan 20 000 at more
        // than one year, the overdraft 700, suppliers 4 000 and VAT 1 200 within it.
        $report = FinancialStatements::compute(self::layout(), self::balance());
        self::assertSame([
            ['Créances clients et comptes rattachés', [800_000, 800_000, 0]],
            ['Autres créances', [50_000, 50_000, 0]],
            ['Total', [850_000, 850_000, 0]],
        ], self::rows(FinancialStatements::maturities($report, false)));
        self::assertSame([
            ['Emprunts et dettes auprès des établissements de crédit', [2_070_000, 70_000, 2_000_000]],
            ['Dettes fournisseurs et comptes rattachés', [400_000, 400_000, 0]],
            ['Dettes fiscales et sociales', [120_000, 120_000, 0]],
            ['Total', [2_590_000, 590_000, 2_000_000]],
        ], self::rows(FinancialStatements::maturities($report, true)));

        // The loan's table says 3 500 of its 20 000 falls due within the year (step 3.5): moved to the
        // first column; a part above what the account holds is capped to it.
        self::assertSame([
            ['Emprunts et dettes auprès des établissements de crédit', [2_070_000, 420_000, 1_650_000]],
            ['Dettes fournisseurs et comptes rattachés', [400_000, 400_000, 0]],
            ['Dettes fiscales et sociales', [120_000, 120_000, 0]],
            ['Total', [2_590_000, 940_000, 1_650_000]],
        ], self::rows(FinancialStatements::maturities($report, true, ['164000' => Money::euros('3500.00')])));
        self::assertSame([2_070_000, 2_070_000, 0], self::rows(FinancialStatements::maturities($report, true, ['164000' => Money::euros('25000.00')]))[0][1]);

        // Accrued interest falls due within the year, whatever its class (review 3.9).
        self::assertTrue(FinancialStatements::isLongTerm('164000', ['16', '17', '26', '27']));
        self::assertFalse(FinancialStatements::isLongTerm('168800', ['16', '17', '26', '27']));
        self::assertFalse(FinancialStatements::isLongTerm('276800', ['16', '17', '26', '27']));
        self::assertFalse(FinancialStatements::isLongTerm('401000', ['16', '17', '26', '27']));
    }

    private static function layout(): StatementLayout
    {
        return StatementLayouts::parse(\dirname(__DIR__, 3).'/fixtures/accounting/financial-statements/pcg-2026.yaml');
    }

    /** @return list<AccountAmount> a balanced trial balance: debits 120 900 = credits 120 900 */
    private static function balance(): array
    {
        return [
            self::account('101300', '-10000.00'), self::account('106100', '-1000.00'), self::account('164000', '-20000.00'),
            self::account('215400', '30000.00'), self::account('281540', '-6000.00'), self::account('370000', '5000.00'),
            self::account('401000', '-4000.00'), self::account('411000', '8000.00'), self::account('445660', '500.00'),
            self::account('445710', '-1200.00'), self::account('512100', '13600.00'), self::account('512200', '-700.00'),
            self::account('607000', '40000.00'), self::account('603700', '-1000.00'), self::account('613200', '2000.00'),
            self::account('641100', '12000.00'), self::account('645100', '4000.00'), self::account('681120', '3000.00'),
            self::account('661100', '600.00'), self::account('695000', '1500.00'), self::account('707000', '-70000.00'),
            self::account('706000', '-5000.00'), self::account('741000', '-1000.00'), self::account('778000', '-300.00'),
        ];
    }

    private static function account(string $number, string $balance): AccountAmount
    {
        return new AccountAmount($number, 'Compte '.$number, Money::euros($balance));
    }

    /**
     * @param list<\App\Service\Closing\Statements\RubricAmounts> $rubrics
     * @param list<string>                                         $codes
     *
     * @return array<string, int>
     */
    private static function rubrics(array $rubrics, array $codes, bool $net = false): array
    {
        $amounts = [];
        foreach ($rubrics as $rubric) {
            if (\in_array($rubric->rubric->code, $codes, true)) {
                $amounts[$rubric->rubric->code] = ($net ? $rubric->net() : $rubric->gross)->jsonSerialize();
            }
        }

        return $amounts;
    }

    /**
     * @param list<FigurePair> $figures
     *
     * @return array<string, int>
     */
    private static function figures(array $figures): array
    {
        $amounts = [];
        foreach ($figures as $figure) {
            $amounts[$figure->code] = $figure->amount->jsonSerialize();
        }

        return $amounts;
    }

    /**
     * @param list<TableRow> $rows
     *
     * @return list<array{string, list<int>}>
     */
    private static function rows(array $rows): array
    {
        return array_map(static fn (TableRow $row): array => [$row->label, array_map(static fn (Money $figure): int => $figure->jsonSerialize(), $row->figures)], $rows);
    }
}
