<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Liasse;

use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Shared\Money;
use App\Service\Tax\Liasse\LiasseForms;
use App\Service\Tax\Liasse\LiasseMappings;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The correspondences of the posts with the cases of the tax return (step 3.7b): one for the PCG 2025
 * and one for the PCG 2026, none for the earlier PCG; every account a dossier receives from those charts,
 * placed in its post on either side, finds exactly one case of the millésime's forms, and every case the
 * correspondence names is a case the forms let one enter.
 */
final class LiasseMappingsTest extends TestCase
{
    use VatFixture;

    public function testThe2025And2026ChartsHaveTheirCorrespondence(): void
    {
        $mappings = self::mappings();

        self::assertSame(['pcg-2025', 'pcg-2026'], $mappings->charts());
        self::assertNull($mappings->for('pcg-anterieur'));
        self::assertNull($mappings->for('../pcg-2025'));
        self::assertSame(['products' => 'FQ', 'charges' => 'GE', 'assets' => 'BZ', 'liabilities' => 'EA'], $mappings->for('pcg-2026')?->rounding);
    }

    #[DataProvider('charts')]
    public function testEveryAccountOfTheChartFindsItsCase(string $chart, string $day): void
    {
        $layout = (new StatementLayouts(\dirname(__DIR__, 4).'/fixtures/accounting/financial-statements'))->for($chart) ?? throw new \LogicException($chart);
        $mapping = self::mappings()->for($chart) ?? throw new \LogicException($chart);
        $reference = (new ReferenceCharts(\dirname(__DIR__, 4).'/fixtures/pcg'))->get($chart) ?? throw new \LogicException($chart);
        $entered = LiasseForms::of(self::regulatoryOn($day))->enteredCodes();

        $missing = [];
        foreach ($reference->copiedAccounts() as $account) {
            $number = str_pad($account->number, 6, '0');
            if ((int) $number[0] > 7 || $layout->isOutside($number)) {
                continue;
            }
            foreach ([Money::cents(1), Money::cents(-1)] as $balance) {
                $rule = $layout->place($number, $balance) ?? throw new \LogicException($number);
                $case = $mapping->caseFor($rule->post, $rule->depreciation, $number);
                if (null === $case || !\in_array($case, $entered, true)) {
                    $missing[] = $number.' '.$rule->post.($rule->depreciation ? ' (amortissement)' : '').' → '.($case ?? 'aucune case');
                }
            }
        }
        self::assertSame([], $missing);
        // The result line of the result post (no number) goes to the 2051's result.
        self::assertSame('DI', $mapping->caseFor('DJ', false, ''));
        foreach ($mapping->sources as $source) {
            self::assertContains($source->case, $entered, $source->case);
        }
        foreach ($mapping->rounding as $case) {
            self::assertContains($case, $entered, $case);
        }
    }

    public function testTheLongestNumberSplitsAPost(): void
    {
        $mapping = self::mappings()->for('pcg-2026') ?? throw new \LogicException('pcg-2026');

        // Production vendue: goods (701 to 703 and their rebates) apart from services.
        self::assertSame(['FD', 'FD', 'FG', 'FG', 'FG'], [$mapping->caseFor('RB', false, '701000'), $mapping->caseFor('RB', false, '709100'), $mapping->caseFor('RB', false, '706000'), $mapping->caseFor('RB', false, '709600'), $mapping->caseFor('RB', false, '709000')]);
        // Work in progress: goods and services, each column apart.
        self::assertSame(['BN', 'BP', 'BO', 'BQ'], [$mapping->caseFor('BB', false, '331000'), $mapping->caseFor('BB', false, '345000'), $mapping->caseFor('BB', true, '393100'), $mapping->caseFor('BB', true, '394000')]);
        self::assertSame(['AT', 'AU'], [$mapping->caseFor('AK', false, '218300'), $mapping->caseFor('AK', true, '281830')]);
        self::assertNull($mapping->caseFor('BE', true, '409100'), 'An advance has no depreciation column here.');
        // The PCG 2025's « autres fonds propres » split by account.
        self::assertSame(['DM', 'DN'], [self::mappings()->for('pcg-2025')?->caseFor('DM', false, '167100'), self::mappings()->for('pcg-2025')?->caseFor('DM', false, '167400')]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function charts(): iterable
    {
        yield 'PCG 2025' => ['pcg-2025', '2025-12-31'];
        yield 'PCG 2026' => ['pcg-2026', '2026-12-31'];
    }

    private static function mappings(): LiasseMappings
    {
        return new LiasseMappings(\dirname(__DIR__, 4).'/fixtures/accounting/liasse');
    }
}
