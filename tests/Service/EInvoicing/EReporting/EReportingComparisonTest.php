<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;
use App\Service\EInvoicing\EReporting\EReportingB2cLine;
use App\Service\EInvoicing\EReporting\EReportingB2cPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingComparison;
use App\Service\EInvoicing\EReporting\EReportingComparisonRow;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The teacher's comparison of a transmission (step 6.3i): what was filed against what the documents give, line by
 * line - the same line, another amount, another category, a line forgotten, a line in excess.
 */
final class EReportingComparisonTest extends TestCase
{
    public function testTransactionsLineByLine(): void
    {
        $filed = new EReportingContent('552100554', true, [
            self::b2c('2026-11-10', 'TPS1', '10', 130000, 13000),
            self::b2c('2026-11-18', 'TLB1', '20', 60000, 12000),
            self::b2c('2026-11-19', 'TLB1', '20', 10000, 2000),
        ], [self::hartmann('LBPS')]);
        $expected = new EReportingContent('552100554', true, [
            self::b2c('2026-11-10', 'TPS1', '10', 130000, 13000),
            self::b2c('2026-11-18', 'TLB1', '20', 75000, 15000),
            self::b2c('2026-11-20', 'TLB1', '20', 5000, 1000),
        ], [self::hartmann('LB')]);

        $rows = EReportingComparison::of($filed, $expected);

        self::assertSame([
            ['B2C', '10/11/2026 · 10 %', false],
            ['B2C', '18/11/2026 · 20 %', true],
            ['B2C', '20/11/2026 · 20 %', true],
            ['B2C', '19/11/2026 · 20 %', true],
            ['International', 'Achat HAR-2026-0041 · Hartmann Beschläge', true],
        ], array_map(static fn (EReportingComparisonRow $row): array => [$row->section, $row->label, $row->hasGap()], $rows));
        self::assertSame([60000, 75000], [$rows[1]->filedFirst?->cents, $rows[1]->expectedFirst?->cents]);
        self::assertTrue($rows[2]->isMissing());
        self::assertTrue($rows[3]->isExtra());
        self::assertSame(['LBPS', 'LB'], [$rows[4]->filedCategory, $rows[4]->expectedCategory]);
    }

    public function testPaymentsLineByLine(): void
    {
        $filed = new EReportingContent('552100554', false, [], [], [], [self::payment('2026-12-05', '20', 34857), self::payment('2026-12-05', '10', 10476)]);
        $expected = new EReportingContent('552100554', false, [], [], [], [self::payment('2026-12-05', '20', 34857), self::payment('2026-12-05', '10', 10476), self::payment('2026-12-20', '20', 12000)]);

        $rows = EReportingComparison::of($filed, $expected);

        self::assertSame([false, false, true], array_map(static fn (EReportingComparisonRow $row): bool => $row->hasGap(), $rows));
        self::assertSame('Encaissé le 20/12/2026 · 20 %', $rows[2]->label);
        self::assertNull($rows[0]->filedSecond);
    }

    private static function b2c(string $day, string $category, string $rate, int $base, int $vat): EReportingB2cLine
    {
        return new EReportingB2cLine(new \DateTimeImmutable($day), $category, $rate, Money::cents($base), Money::cents($vat), []);
    }

    private static function hartmann(string $category): EReportingInternationalLine
    {
        return new EReportingInternationalLine(EReportingInternationalLine::PURCHASE, null, 'purchase_invoice', 'HAR-2026-0041', new \DateTimeImmutable('2026-11-12'), 'Hartmann Beschläge', 'DE', 'DE999999999', $category, null, null, [new VatLine('20', Money::cents(156000), Money::cents(31200))]);
    }

    private static function payment(string $day, string $rate, int $amount): EReportingB2cPaymentLine
    {
        return new EReportingB2cPaymentLine(new \DateTimeImmutable($day), $rate, Money::cents($amount), []);
    }
}
