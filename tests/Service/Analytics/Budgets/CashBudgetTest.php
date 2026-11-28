<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Budgets;

use App\Enum\Analytics\BudgetCashLine;
use App\Service\Analytics\Budgets\BudgetProduct;
use App\Service\Analytics\Budgets\BudgetRefused;
use App\Service\Analytics\Budgets\BudgetResult;
use App\Service\Analytics\Budgets\BudgetRounding;
use App\Service\Analytics\Budgets\CashBudget;
use App\Service\Analytics\Budgets\CashInput;
use App\Service\Analytics\Budgets\ForecastStatements;
use App\Service\Analytics\Budgets\Investment;
use App\Service\Analytics\Budgets\OpeningBalance;
use App\Service\Analytics\Budgets\ProductPlan;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The budgets of investments, VAT and cash, then the forecast statements, on a case written by hand
 * (lot 5, step 5.3): every expected figure below was worked out on paper.
 */
final class CashBudgetTest extends TestCase
{
    /**
     * January to March 2027, VAT 20 %. Sales HT 10 000, 12 000, 15 000, collected 40 % the same
     * month and 60 % the next; purchases HT 4 000, 5 000, 3 000, paid the next month.
     * Opening: fixed assets 50 000, stocks 8 000, receivables 9 000 (6 000 then 3 000 collected),
     * other assets 1 000 (they stay), cash 3 000 = equity 53 000, loans 10 000, payables 5 000 and liabilities 3 000 (paid in
     * January). External charges HT 1 000 a month, personnel 4 000, existing depreciation 500, a loan
     * of 20 000 in February, 1 000 repaid and 100 of interest a month. A machine of 18 000 HT in
     * February, five years.
     *
     *   Machine: VAT 3 600, paid 21 600 in February; 18 000 ÷ 60 = 300 a month from February.
     *   VAT: January collected 2 000, deductible 800 + 200 = 1 000, due 1 000 (paid in February);
     *        February 2 400 − (1 000 + 200 + 3 600) = −2 400: credit 2 400;
     *        March 3 000 − (600 + 200) − 2 400 = −200: credit 200.
     *   Sales TTC 12 000, 14 400, 18 000: collected 4 800; 7 200 + 5 760 = 12 960; 8 640 + 7 200 =
     *   15 840; 10 800 after March. Purchases TTC 4 800, 6 000, 3 600: paid 0, 4 800, 6 000; 3 600 after.
     *   Receipts 10 800, 35 960, 15 840; payments 14 300, 33 700, 12 300.
     *   Cash 3 000 → −500 → 1 760 → 5 300: a financing need of 500 in January.
     */
    public function testTextbookCashBudget(): void
    {
        $result = CashBudget::compute(self::input());

        [$machine] = $result->investments;
        self::assertSame([360_000, 2_160_000, 30_000], [$machine->vat->cents, $machine->paid->cents, $machine->monthly->cents]);
        self::assertSame([0, 30_000, 30_000], self::cents($machine->depreciation));
        self::assertSame([50_000, 80_000, 80_000], self::cents($result->depreciation));

        self::assertSame([200_000, 240_000, 300_000], self::cents($result->vat['collected']));
        self::assertSame([100_000, 480_000, 80_000], self::cents($result->vat['deductible']));
        self::assertSame([100_000, 0, 0], self::cents($result->vat['due']));
        self::assertSame([0, 240_000, 20_000], self::cents($result->vat['credit']));
        self::assertSame([0, 100_000, 0], self::cents($result->vat['paid']));
        self::assertSame(-20_000, $result->vatPosition()->cents);

        self::assertSame([480_000, 1_296_000, 1_584_000], self::cents($result->receipts['sales']));
        self::assertSame(1_080_000, $result->uncollectedSales->cents);
        self::assertSame([0, 480_000, 600_000], self::cents($result->payments['purchases']));
        self::assertSame(360_000, $result->unpaidPurchases->cents);
        self::assertSame([1_080_000, 3_596_000, 1_584_000], self::cents($result->receipts['total']));
        self::assertSame([1_430_000, 3_370_000, 1_230_000], self::cents($result->payments['total']));
        self::assertSame([300_000, -50_000, 176_000], self::cents($result->openingCash));
        self::assertSame([-50_000, 176_000, 530_000], self::cents($result->closingCash));
        self::assertSame(50_000, $result->financingNeed->cents);
        self::assertSame(0, $result->needMonth);
    }

    /**
     * The same budget's statements. Product A in stock 20, 22, 18 at a unit cost of 400,00: 8 000,
     * 8 800, 7 200 - changes 0, −800, 1 600 (800). Sales 37 000; charges 12 000 + 800 + 3 000 +
     * 12 000 + 2 100 + 300 = 30 200; result 6 800 (400, 1 900, 4 500); tax 25 % 1 700; net 5 100.
     * Balance sheet: fixed 50 000 + 18 000 − 2 100 = 65 900, stocks 7 200, receivables 10 800, other
     * receivables 1 000, VAT credit 200, cash 5 300 = 90 400; equity 53 000, result 5 100, loans
     * 27 000, payables 3 600, liabilities 1 700 = 90 400.
     */
    public function testTextbookStatementsBalance(): void
    {
        $cash = CashBudget::compute(self::input());
        $statements = ForecastStatements::compute($cash, self::plan(), ['A' => Money::cents(40_000)], BigDecimal::of('25'));

        self::assertSame([800_000, 880_000, 720_000], self::cents($statements->stocks));
        self::assertSame([0, -80_000, 160_000], self::cents($statements->lines['stocks']));
        self::assertSame([40_000, 190_000, 450_000], self::cents($statements->results));
        self::assertSame(680_000, $statements->beforeTax->cents);
        self::assertSame(170_000, $statements->tax->cents);
        self::assertSame(510_000, $statements->net->cents);
        self::assertSame(['fixedAssets' => 6_590_000, 'stocks' => 720_000, 'receivables' => 1_080_000, 'otherAssets' => 100_000, 'vatCredit' => 20_000, 'cash' => 530_000], array_map(static fn (Money $m): int => $m->cents, $statements->assets));
        self::assertSame(['equity' => 5_300_000, 'result' => 510_000, 'loans' => 2_700_000, 'payables' => 360_000, 'liabilities' => 170_000, 'overdraft' => 0], array_map(static fn (Money $m): int => $m->cents, $statements->liabilities));
        self::assertSame(9_040_000, $statements->assetsTotal()->cents);
        self::assertTrue($statements->balanced());
    }

    /** A loss pays no tax; an overdraft at the end goes to the liabilities, and it still balances. */
    public function testOverdraftAndLossBalance(): void
    {
        $lines = self::lines();
        $lines[BudgetCashLine::Personnel->value] = [Money::euros('20000'), Money::euros('20000'), Money::euros('20000')];
        $statements = ForecastStatements::compute(CashBudget::compute(self::input($lines)), self::plan(), ['A' => Money::cents(40_000)], BigDecimal::of('25'));

        self::assertTrue($statements->beforeTax->isNegative());
        self::assertTrue($statements->tax->isZero());
        self::assertTrue($statements->liabilities['overdraft']->isPositive());
        self::assertTrue($statements->assets['cash']->isZero());
        self::assertTrue($statements->balanced());
    }

    /**
     * Terms that do not fall on the cent: 1 000,01 at 33,33 / 33,33 / 33,34 % → exact shares
     * 33 330,33…, 33 330,33… and 33 340,33… cents: floors 333,30, 333,30, 333,40 and the cent left to
     * the largest remainder (the third: 0,3334 against 0,3333) - 333,30, 333,30, 333,41. 2 000,00
     * over ten years is 16,666… a month → 16,67. A VAT of 5,5 % on 333,33 is
     * 18,33315 → 18,33.
     */
    public function testRoundings(): void
    {
        self::assertSame([33_330, 33_330, 33_341], self::cents(BudgetRounding::terms(Money::cents(100_001), [BigDecimal::of('33.33'), BigDecimal::of('33.33'), BigDecimal::of('33.34')])));
        self::assertSame(1_833, BudgetRounding::percent(Money::cents(33_333), BigDecimal::of('5.5'))->cents);
        self::assertSame(1_667, BudgetRounding::monthlyDepreciation(Money::cents(200_000), 10)->cents);
    }

    public function testRefusals(): void
    {
        $refused = static function (callable $make): string {
            try {
                CashBudget::compute($make());
            } catch (BudgetRefused $refused) {
                return $refused->getMessage();
            }

            return '';
        };
        self::assertSame('Les délais des ventes doivent faire 100 %.', $refused(static fn (): CashInput => self::input(collection: ['40', '50', '0'])));
        self::assertSame('Le bilan d’ouverture ne s’équilibre pas.', $refused(static fn (): CashInput => self::input(cash: '3001')));
        $lines = self::lines();
        $lines[BudgetCashLine::Receivables->value] = [Money::euros('6000'), Money::euros('3001'), Money::zero()];
        self::assertSame('L’échéancier d’un poste du bilan d’ouverture dépasse son montant.', $refused(static fn (): CashInput => self::input($lines)));
    }

    /** @return array<string, list<Money>> */
    private static function lines(): array
    {
        $monthly = static fn (string ...$euros): array => array_values(array_map(static fn (string $e): Money => Money::euros($e), $euros));

        return [
            BudgetCashLine::Receivables->value => $monthly('6000', '3000', '0'),
            BudgetCashLine::Payables->value => $monthly('5000', '0', '0'),
            BudgetCashLine::Liabilities->value => $monthly('3000', '0', '0'),
            BudgetCashLine::External->value => $monthly('1000', '1000', '1000'),
            BudgetCashLine::Personnel->value => $monthly('4000', '4000', '4000'),
            BudgetCashLine::Depreciation->value => $monthly('500', '500', '500'),
            BudgetCashLine::Loan->value => $monthly('0', '20000', '0'),
            BudgetCashLine::Repayment->value => $monthly('1000', '1000', '1000'),
            BudgetCashLine::Interest->value => $monthly('100', '100', '100'),
        ];
    }

    /**
     * @param array<string, list<Money>>|null $lines
     * @param list<string>                    $collection
     */
    private static function input(?array $lines = null, array $collection = ['40', '60', '0'], string $cash = '3000'): CashInput
    {
        $euros = static fn (string ...$values): array => array_values(array_map(static fn (string $e): Money => Money::euros($e), $values));

        return new CashInput(
            self::months(),
            $euros('10000', '12000', '15000'),
            $euros('4000', '5000', '3000'),
            BigDecimal::of('20'),
            array_map(static fn (string $p): BigDecimal => BigDecimal::of($p), $collection),
            [BigDecimal::zero(), BigDecimal::of('100'), BigDecimal::zero()],
            new OpeningBalance(Money::euros('50000'), Money::euros('8000'), Money::euros('9000'), Money::euros('1000'), Money::euros($cash), Money::euros('53000'), Money::euros('10000'), Money::euros('5000'), Money::euros('3000')),
            $lines ?? self::lines(),
            [new Investment('Machine', 1, Money::euros('18000'), 5)],
        );
    }

    /** A budget whose only product A is in stock 20, 22 and 18 at the months' ends. */
    private static function plan(): BudgetResult
    {
        $q = static fn (string ...$values): array => array_values(array_map(static fn (string $v): BigDecimal => BigDecimal::of($v), $values));
        $product = new BudgetProduct('A', 'Produit A', 'u', Money::euros('500'), BigDecimal::of('20'), $q('20', '24', '30'), $q('20', '22', '18'), []);

        return new BudgetResult(self::months(), [new ProductPlan($product, [Money::euros('10000'), Money::euros('12000'), Money::euros('15000')], $q('20', '20', '22'), $q('20', '26', '26'))], [], []);
    }

    /** @return list<\DateTimeImmutable> */
    private static function months(): array
    {
        return [new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-02-01'), new \DateTimeImmutable('2027-03-01')];
    }

    /**
     * @param list<Money> $amounts
     *
     * @return list<int>
     */
    private static function cents(array $amounts): array
    {
        return array_map(static fn (Money $m): int => $m->cents, $amounts);
    }
}
