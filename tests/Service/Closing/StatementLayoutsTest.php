<?php

declare(strict_types=1);

namespace App\Tests\Service\Closing;

use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Shared\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The layouts of the financial statements (step 3.6): one for the PCG 2025 and one for the PCG 2026,
 * none for the earlier PCG (plan README § 9 bis); every account a dossier receives from those charts
 * finds its post, whichever side its balance is on, or is one the model leaves out on purpose.
 */
final class StatementLayoutsTest extends TestCase
{
    public function testThe2025And2026ChartsHaveTheirStatementsAndTheEarlierOneHasNone(): void
    {
        $layouts = self::layouts();

        self::assertSame(['pcg-2025', 'pcg-2026'], $layouts->charts());
        self::assertNull($layouts->for('pcg-anterieur'));
        self::assertNull($layouts->for(null));
        self::assertNull($layouts->for('../pcg-2025'));
        self::assertSame('pcg-2026', $layouts->for('pcg-2026')?->chart);
    }

    #[DataProvider('charts')]
    public function testEveryAccountOfTheChartFindsItsPost(string $chart): void
    {
        $layout = self::layouts()->for($chart) ?? throw new \LogicException($chart);
        $reference = (new ReferenceCharts(\dirname(__DIR__, 3).'/fixtures/pcg'))->get($chart) ?? throw new \LogicException($chart);

        $missing = [];
        foreach ($reference->copiedAccounts() as $account) {
            $number = str_pad($account->number, 6, '0');
            if ((int) $number[0] > 7 || $layout->isOutside($number)) {
                continue;
            }
            foreach ([Money::cents(1), Money::cents(-1)] as $balance) {
                if (null === $layout->place($number, $balance)) {
                    $missing[] = $account->number.($balance->isPositive() ? ' D' : ' C');
                }
            }
        }
        self::assertSame([], $missing);
    }

    public function testTheLongestNumberWinsAndSidesSplitTheMarkedAccounts(): void
    {
        $layout = self::layouts()->for('pcg-2026') ?? throw new \LogicException('pcg-2026');
        $debit = Money::cents(100);
        $credit = Money::cents(-100);

        self::assertSame('BK', $layout->place('508000', $debit)?->post);
        self::assertSame('BJ', $layout->place('502000', $debit)?->post);
        self::assertSame('FJ', $layout->place('509000', $credit)?->post);
        self::assertSame(['BM', 'FC'], [$layout->place('512100', $debit)?->post, $layout->place('512100', $credit)?->post]);
        self::assertSame(['BG', 'FH'], [$layout->place('445660', $debit)?->post, $layout->place('445660', $credit)?->post]);
        self::assertSame('BI', $layout->place('456200', $credit)?->post);
        self::assertSame(['RH', 'RI', 'TA'], [$layout->place('757000', $credit)?->post, $layout->place('758700', $credit)?->post, $layout->place('755000', $credit)?->post]);
        $rule = $layout->place('281540', $credit);
        self::assertNotNull($rule);
        self::assertTrue($rule->depreciation);
        // 2026: the « autres fonds propres » are a rubric of their own, 1682 a debt.
        self::assertSame(['DN', 'FD', 'DO'], [$layout->place('167300', $credit)?->post, $layout->place('168200', $credit)?->post, $layout->place('229000', $credit)?->post]);
        self::assertNull($layout->place('471000', $debit));
        self::assertTrue($layout->isOutside('471000'));
    }

    /** @return iterable<string, array{string}> */
    public static function charts(): iterable
    {
        yield 'PCG 2025' => ['pcg-2025'];
        yield 'PCG 2026' => ['pcg-2026'];
    }

    private static function layouts(): StatementLayouts
    {
        return new StatementLayouts(\dirname(__DIR__, 3).'/fixtures/accounting/financial-statements');
    }
}
