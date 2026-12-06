<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Service\EInvoicing\EReporting\EReportingB2cPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\EInvoicing\EReporting\EReportingPaidInvoice;
use App\Service\EInvoicing\EReporting\EReportingPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingPayments;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The payments a period transmits (step 6.3i), worked by hand: a private customer's invoice at two rates -
 * 1 000,00 HT at 20 % (1 200,00 TTC) and 500,00 HT at 10 % (550,00 TTC), 1 750,00 in all -, paid in parts.
 */
final class EReportingPaymentsTest extends TestCase
{
    private const string FROM = '2026-12-01';
    private const string TO = '2026-12-31';

    public function testAPartialPaymentIsSplitByRateAndAggregatedByDay(): void
    {
        // 333,33 on 05/12: 333,33 × 1 200 / 1 750 = 228,5691 → 228,57 ; 333,33 × 550 / 1 750 = 104,7608 → 104,76.
        // FV-2026-0301, 120,00 TTC at 20 %, paid whole the same day: the day's 20 % is 228,57 + 120,00 = 348,57.
        $content = self::payments([
            self::moulin([['2026-12-05', 33333]]),
            self::invoice('FV-2026-0301', 'Vial, Martine', true, 'FR', null, ['20' => 12000], [['2026-12-05', 12000]]),
        ]);

        self::assertSame([
            ['2026-12-05', '20', 34857, ['FV-2026-0300', 'FV-2026-0301']],
            ['2026-12-05', '10', 10476, ['FV-2026-0300']],
        ], self::b2c($content));
        self::assertSame([], $content->internationalPayments);
        self::assertSame([], $content->b2c);
        self::assertSame([], $content->international);
    }

    public function testAPaymentThatSettlesTheInvoiceTakesWhatIsLeftAtEachRate(): void
    {
        // 350,00 on 28/11, before the period: 240,00 at 20 % (350 × 1 200 / 1 750) and 110,00 at 10 %; then 1 400,00
        // on 15/12, the rest: 1 200 - 240 = 960,00 and 550 - 110 = 440,00. Only December's is transmitted.
        $content = self::payments([self::moulin([['2026-12-15', 140000], ['2026-11-28', 35000]])]);

        self::assertSame([['2026-12-15', '20', 96000, ['FV-2026-0300']], ['2026-12-15', '10', 44000, ['FV-2026-0300']]], self::b2c($content));
    }

    public function testAForeignProfessionalIsTransmittedInvoiceByInvoiceAndDayByDay(): void
    {
        // Legno Design, 4 000,00 exempt (0 %): 1 000,00 and 500,00 on 10/12, 2 500,00 on 22/12.
        $legno = self::invoice('FV-2026-0310', 'Legno Design', false, 'IT', 'IT99999999999', ['0' => 400000], [['2026-12-10', 100000], ['2026-12-10', 50000], ['2026-12-22', 250000]]);

        $lines = self::payments([$legno])->internationalPayments;

        self::assertCount(2, $lines);
        self::assertSame(['FV-2026-0310', '2026-12-10', 'IT99999999999', ['0' => 150000]], self::international($lines[0]));
        self::assertSame(['FV-2026-0310', '2026-12-22', 'IT99999999999', ['0' => 250000]], self::international($lines[1]));
        self::assertSame(400000, $lines[0]->totals[0]->cents);
    }

    public function testNothingOutsideTheScope(): void
    {
        $rivoire = self::invoice('FV-2026-0320', 'Agencements Rivoire', false, 'FR', 'FR12345678901', ['20' => 120000], [['2026-12-05', 120000]]);
        $deposited = self::invoice('FV-2026-0321', 'Girard, Jean', true, 'FR', null, ['20' => 12000], [['2026-12-05', 12000]], deposited: true);

        // A professional established in France, an invoice deposited on the platform (its 212 transmits it).
        self::assertTrue(self::payments([$rivoire, $deposited])->isEmpty());
        // A dossier that opted for the debits transmits no payment.
        $content = EReportingPayments::of([self::moulin([['2026-12-05', 33333]])], new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO), '552100554', true);
        self::assertTrue($content->isEmpty());
        self::assertTrue($content->debitsOption);
    }

    public function testTheContentIsFrozenAndReadBack(): void
    {
        $content = self::payments([self::moulin([['2026-12-05', 33333]]), self::invoice('FV-2026-0310', 'Legno Design', false, 'IT', null, ['0' => 400000], [['2026-12-10', 100000]])]);
        $row = json_decode((string) json_encode($content->toArray()), true);
        self::assertIsArray($row);

        self::assertSame($content->toArray(), EReportingContent::fromArray($row)->toArray());
        // A transmission of transactions frozen before the payments existed reads back without them.
        unset($row['b2cPayments'], $row['internationalPayments']);
        self::assertSame([], EReportingContent::fromArray($row)->b2cPayments);
    }

    /** @param list<array{string, int}> $payments */
    private static function moulin(array $payments): EReportingPaidInvoice
    {
        return self::invoice('FV-2026-0300', 'Moulin, Paul', true, 'FR', null, ['20' => 120000, '10' => 55000], $payments);
    }

    /**
     * @param array<array-key, int>    $totals
     * @param list<array{string, int}> $payments
     */
    private static function invoice(string $number, string $customer, bool $individual, string $country, ?string $vatNumber, array $totals, array $payments, bool $deposited = false): EReportingPaidInvoice
    {
        return new EReportingPaidInvoice(
            null,
            $number,
            new \DateTimeImmutable('2026-11-20'),
            $customer,
            $individual,
            $country,
            $vatNumber,
            $deposited,
            array_map(static fn (int $cents): Money => Money::cents($cents), $totals),
            array_map(static fn (array $payment): array => ['paidOn' => new \DateTimeImmutable($payment[0]), 'amount' => Money::cents($payment[1])], $payments),
        );
    }

    /** @param list<EReportingPaidInvoice> $invoices */
    private static function payments(array $invoices): EReportingContent
    {
        return EReportingPayments::of($invoices, new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO), '552100554', false);
    }

    /** @return list<array{string, string, int, list<string>}> */
    private static function b2c(EReportingContent $content): array
    {
        return array_map(static fn (EReportingB2cPaymentLine $line): array => [$line->day->format('Y-m-d'), $line->rate, $line->amount->cents, array_column($line->sources, 'number')], $content->b2cPayments);
    }

    /** @return array{string, string, ?string, array<int|string, int>} */
    private static function international(EReportingPaymentLine $line): array
    {
        return [$line->number, $line->paidOn->format('Y-m-d'), $line->partyId, array_map(static fn (Money $amount): int => $amount->cents, $line->byRate)];
    }
}
