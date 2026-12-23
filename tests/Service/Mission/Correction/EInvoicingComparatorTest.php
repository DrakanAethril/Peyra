<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Enum\Mission\EInvoicingGapType;
use App\Service\EInvoicing\EInvoicingFacts;
use App\Service\Mission\Correction\EInvoicingComparator;
use App\Service\Mission\Correction\EInvoicingGap;
use App\Service\Mission\Correction\GapSentences;
use PHPUnit\Framework\TestCase;

/**
 * A student's electronic invoicing against the answer key (step 6.3j2), on facts written by hand: each gap of the
 * invoices issued, of the buyer's answers and of the e-reporting, period by period and line by line, with the
 * counts the positioning reads.
 *
 * @phpstan-import-type Facts from EInvoicingFacts
 * @phpstan-import-type FilingFact from EInvoicingFacts
 */
final class EInvoicingComparatorTest extends TestCase
{
    private const string NBSP = "\u{a0}";

    public function testTheSameFactsHaveNoGap(): void
    {
        $facts = self::facts(
            [self::issued('FV-2026-0001', 'C0019')],
            [self::received('FA-11', '111111111', 210, 'TX_TVA_ERR')],
            [self::filing('ER-1', 'transactions', '2026-12-01', '2026-12-10', '2026-12-20', '2026-12-20', [self::b2c('2026-12-03', 'TLB1', '20', 50000, 10000)])],
        );

        $comparison = EInvoicingComparator::compare($facts, $facts);

        self::assertSame([], $comparison->gaps);
        self::assertSame(['issued' => 1, 'received' => 1, 'filings' => 1], $comparison->expected);
        self::assertSame(3, $comparison->conformingCount());
        self::assertSame(0, $comparison->extraCount());
    }

    public function testInvoicesIssued(): void
    {
        $expected = self::facts([
            self::issued('FV-1', 'C1'),
            self::issued('FV-2', 'C2'),
            self::issued('FV-3', 'C3'),
            self::issued('FV-9', 'C4'),
        ]);
        $submitted = self::facts([
            self::issued('FV-1', 'C1'),
            // FV-2 is the student's FV-4 (same customer), refused and never cancelled.
            self::issued('FV-4', 'C2', null, true, false),
            // Rejected by the platform, cancelled, and replaced by FV-8: the replacement is no gap.
            self::issued('FV-3', 'C3', 'SIREN_ERR', true, true),
            self::issued('FV-8', 'C3'),
            // Deposited beyond the answer key.
            self::issued('FV-5', 'C9'),
        ]);

        $comparison = EInvoicingComparator::compare($expected, $submitted);

        self::assertSame([
            ['not_cancelled', 'issued|FV-2', 'FV-4 · C2', null, null, null],
            ['rejected', 'issued|FV-3', 'FV-3 · C3', null, null, 'motif SIREN_ERR'],
            ['not_deposited', 'issued|FV-9', 'FV-9 · C4', null, null, null],
            ['extra_deposit', null, 'FV-5 · C9', null, null, null],
        ], self::rows($comparison->gaps));
        self::assertSame(1, $comparison->conforming('issued'), 'FV-1 alone');
        self::assertSame(1, $comparison->extraCount());
        self::assertCount(4, $comparison->gapsOf('issued'));
    }

    /** The 209, the 212 and the invoices of before the mission to cancel (step 12.2); the student's own number followed. */
    public function testWhatFollowsAnInvoice(): void
    {
        $collected = static fn (string $key, string $number, string $day, array $amounts): array => ['key' => $key, 'number' => $number, 'customer' => 'C1', 'paidOn' => $day, 'amounts' => $amounts];
        $expected = self::facts([self::issued('FV-1', 'C1')]) + [
            'cancelled' => [['key' => 'FV-0', 'number' => 'FV-0', 'customer' => 'C0'], ['key' => 'FV-1', 'number' => 'FV-1', 'customer' => 'C1']],
            'completed' => [['key' => 'FV-5#1', 'number' => 'FV-5', 'customer' => 'C5']],
            'collected' => [
                $collected('FV-1#1', 'FV-1', '2026-12-31', ['20' => 78000]),
                $collected('FV-2#2', 'FV-2', '2026-12-24', ['20' => 100000]),
                $collected('FV-3#1', 'FV-3', '2026-12-24', ['20' => 50000]),
                $collected('FV-4#1', 'FV-4', '2026-12-28', ['10' => 11000, '20' => 12000]),
            ],
        ];
        self::assertSame([], EInvoicingComparator::compare($expected, $expected)->gaps);

        $submitted = self::facts([self::issued('FV-7', 'C1')]) + [
            'cancelled' => [],
            'completed' => [],
            'collected' => [
                $collected('FV-7#1', 'FV-7', '2026-12-31', ['20' => 78000]),
                $collected('FV-2#1', 'FV-2', '2026-12-31', ['20' => 100000]),
                $collected('FV-3#1', 'FV-3', '2026-12-24', ['20' => 60000]),
                $collected('FV-8#1', 'FV-8', '2026-12-24', ['20' => 1000]),
            ],
        ];
        $comparison = EInvoicingComparator::compare($expected, $submitted);

        self::assertSame([
            ['not_cancelled', 'cancelled|FV-0', 'FV-0 · C0', null, null, null],
            ['not_completed', 'completed|FV-5#1', 'FV-5 · C5', null, null, null],
            ['day', 'collected|FV-2#2', 'FV-2 · C1', 'Encaissement du 24/12/2026', '24/12/2026', '31/12/2026'],
            ['amount', 'collected|FV-3#1', 'FV-3 · C1', 'Encaissement du 24/12/2026', '500,00', '600,00'],
            ['not_collected', 'collected|FV-4#1', 'FV-4 · C1', 'Encaissement du 28/12/2026', '110,00 à 10'.self::NBSP.'% + 120,00 à 20'.self::NBSP.'%', null],
            ['extra_collection', null, 'FV-8 · C1', 'Encaissement du 24/12/2026', null, '10,00'],
        ], self::rows($comparison->gaps));
        self::assertSame(['issued' => 1, 'received' => 0, 'filings' => 0, 'cancelled' => 1, 'completed' => 1, 'collected' => 4], $comparison->expected);
        self::assertSame([1, 1, 2], [$comparison->conforming('collected'), $comparison->extraCount(), $comparison->conformingCount()]);
        self::assertStringEndsWith('statut « Encaissée » non transmis (110,00 à 10'.self::NBSP.'% + 120,00 à 20'.self::NBSP.'%)', GapSentences::einvoicing($comparison->gaps[4]));
    }

    /** An answer key recorded before step 12.2: nothing is said of what it never held, whatever the copy did. */
    public function testARecordOfBeforeSaysWhatItSaid(): void
    {
        $student = self::facts([self::issued('FV-1', 'C1')]) + [
            'cancelled' => [['key' => 'FV-0', 'number' => 'FV-0', 'customer' => 'C0']],
            'completed' => [],
            'collected' => [['key' => 'FV-1#1', 'number' => 'FV-1', 'customer' => 'C1', 'paidOn' => '2026-12-31', 'amounts' => ['20' => 1]]],
        ];
        $read = EInvoicingFacts::outside($student, ['issued' => [], 'received' => [], 'filings' => []]);
        self::assertSame(self::facts([self::issued('FV-1', 'C1')]), $read);
        self::assertSame([], EInvoicingComparator::compare(self::facts([self::issued('FV-1', 'C1')]), $student)->gaps);
        self::assertSame(['issued' => 1, 'received' => 0, 'filings' => 0], EInvoicingComparator::compare(self::facts([self::issued('FV-1', 'C1')]), $read)->expected);
        self::assertSame(['issued' => [], 'received' => [], 'filings' => [], 'cancelled' => [], 'completed' => [], 'collected' => []], EInvoicingFacts::outside($student, EInvoicingFacts::keys($student)));
    }

    public function testAnExtraDepositRefusedAndNeverCancelledIsTwoGaps(): void
    {
        $comparison = EInvoicingComparator::compare(self::facts(), self::facts([self::issued('FV-5', 'C9', null, true, false)]));

        self::assertSame([['extra_deposit', null, 'FV-5 · C9', null, null, null], ['not_cancelled', null, 'FV-5 · C9', null, null, null]], self::rows($comparison->gaps));
        self::assertSame(2, $comparison->extraCount());
    }

    public function testBuyersAnswers(): void
    {
        $expected = self::facts([], [
            self::received('FA-1', '111', 205),
            self::received('FA-2', '111', 210, 'TX_TVA_ERR'),
            self::received('FA-3', '222', 210, 'DEST_ERR'),
            self::received('FA-4', '222', null), // the answer key gave none: nothing expected
            self::received('FA-5', '333', 207),
        ]);
        $submitted = self::facts([], [
            self::received('FA-1', '111', 205),
            self::received('FA-2', '111', 210, 'DEST_ERR'),
            self::received('FA-3', '222', 205),
            self::received('FA-4', '222', 205),
            self::received('FA-5', '333', null),
        ]);

        $comparison = EInvoicingComparator::compare($expected, $submitted);

        self::assertSame([
            ['reason_differs', 'received|FA-2|111', 'FA-2 · Fournisseur 111', null, 'motif TX_TVA_ERR', 'motif DEST_ERR'],
            ['answer_differs', 'received|FA-3|222', 'FA-3 · Fournisseur 222', null, '210 Refusée, motif DEST_ERR', '205 Approuvée'],
            ['answer_missing', 'received|FA-5|333', 'FA-5 · Fournisseur 333', null, '207 En litige', null],
        ], self::rows($comparison->gaps));
        self::assertSame(['issued' => 0, 'received' => 4, 'filings' => 0], $comparison->expected);
        self::assertSame(1, $comparison->conformingCount());
    }

    public function testEReportingPeriodByPeriodAndLineByLine(): void
    {
        $expected = self::facts([], [], [
            self::filing('ER-1', 'transactions', '2026-12-01', '2026-12-10', '2026-12-20', '2026-12-20', [
                self::b2c('2026-12-03', 'TLB1', '20', 50000, 10000),
                self::b2c('2026-12-05', 'TPS1', '20', 40000, 8000),
                self::b2c('2026-12-07', 'TLB1', '5.5', 20000, 1100),
                self::b2c('2026-12-08', 'TPS1', '10', 30000, 3000),
            ], [['direction' => 'sale', 'number' => 'FV-10', 'date' => '2026-12-04', 'category' => 'LB', 'base' => 80000, 'vat' => 0]]),
            self::filing('ER-2', 'transactions', '2026-12-11', '2026-12-20', '2026-12-30', '2026-12-30', [self::b2c('2026-12-12', 'TLB1', '20', 10000, 2000)]),
            self::filing('ER-3', 'payments', '2026-12-01', '2026-12-31', '2027-01-10', '2027-01-10', [], [], [['day' => '2026-12-06', 'rate' => '20', 'amount' => 60000]], [['number' => 'FV-10', 'paidOn' => '2026-12-09', 'amount' => 80000]]),
        ]);
        $submitted = self::facts([], [], [
            // Filed two days late: the VAT of a line, a line a day later, another category, a line forgotten, one too many, the category of the export.
            self::filing('ER-7', 'transactions', '2026-12-01', '2026-12-10', '2026-12-22', '2026-12-20', [
                self::b2c('2026-12-03', 'TLB1', '20', 50000, 9000),
                self::b2c('2026-12-06', 'TPS1', '20', 40000, 8000),
                self::b2c('2026-12-07', 'TPS1', '5.5', 20000, 1100),
                self::b2c('2026-12-09', 'TLB1', '20', 1000, 200),
            ], [['direction' => 'sale', 'number' => 'FV-10', 'date' => '2026-12-04', 'category' => 'PS', 'base' => 80000, 'vat' => 0]]),
            // The second decade forgotten; the payment of the export dated the day after.
            self::filing('ER-8', 'payments', '2026-12-01', '2026-12-31', '2027-01-08', '2027-01-10', [], [], [['day' => '2026-12-06', 'rate' => '20', 'amount' => 60000]], [['number' => 'FV-10', 'paidOn' => '2026-12-10', 'amount' => 80000]]),
        ]);

        $comparison = EInvoicingComparator::compare($expected, $submitted);

        $first = 'Transactions du 01/12/2026 au 10/12/2026';
        self::assertSame([
            ['day', 'filings|payments|2026-12-01', 'Paiements du 01/12/2026 au 31/12/2026', 'Paiement FV-10 du 09/12/2026', '09/12/2026', '10/12/2026'],
            ['period_late', 'filings|transactions|2026-12-01', $first, null, '20/12/2026', '22/12/2026'],
            ['amount', 'filings|transactions|2026-12-01', $first, 'B2C 03/12/2026 · TLB1 · 20'.self::NBSP.'%', '500,00 HT, 100,00 TVA', '500,00 HT, 90,00 TVA'],
            ['day', 'filings|transactions|2026-12-01', $first, 'B2C 05/12/2026 · TPS1 · 20'.self::NBSP.'%', '05/12/2026', '06/12/2026'],
            ['category', 'filings|transactions|2026-12-01', $first, 'B2C 07/12/2026 · TLB1 · 5,5'.self::NBSP.'%', 'TLB1', 'TPS1'],
            ['missing_line', 'filings|transactions|2026-12-01', $first, 'B2C 08/12/2026 · TPS1 · 10'.self::NBSP.'%', '300,00 HT, 30,00 TVA', null],
            ['extra_line', 'filings|transactions|2026-12-01', $first, 'B2C 09/12/2026 · TLB1 · 20'.self::NBSP.'%', null, '10,00 HT, 2,00 TVA'],
            ['category', 'filings|transactions|2026-12-01', $first, 'Vente FV-10', 'LB', 'PS'],
            ['period_not_filed', 'filings|transactions|2026-12-11', 'Transactions du 11/12/2026 au 20/12/2026', null, 'échéance le 30/12/2026', null],
        ], self::rows($comparison->gaps));
        self::assertSame(3, $comparison->expected['filings']);
        self::assertSame(0, $comparison->conforming('filings'));
    }

    /** Step 9B.9b: a mission given after a deadline - the answer key itself files late - counts it against nobody. */
    public function testADeadlineAlreadyPassedForTheAnswerKeyIsNoGap(): void
    {
        $filing = static fn (string $number): array => self::filing($number, 'transactions', '2026-12-01', '2026-12-10', '2026-12-31', '2026-12-21', [self::b2c('2026-12-01', 'TPS1', '20', 145000, 29000)]);

        $comparison = EInvoicingComparator::compare(self::facts([], [], [$filing('ER-1')]), self::facts([], [], [$filing('ER-2')]));

        self::assertSame([], self::rows($comparison->gaps));
        self::assertSame(1, $comparison->conforming('filings'));
    }

    public function testEachGapInWords(): void
    {
        self::assertSame('FV-9 · C4 : facture non déposée sur la plateforme', GapSentences::einvoicing(new EInvoicingGap(EInvoicingGapType::NotDeposited, 'issued|FV-9', 'FV-9 · C4')));
        self::assertSame('FA-2 · Scierie : refusée, motif DEST_ERR au lieu de motif TX_TVA_ERR', GapSentences::einvoicing(new EInvoicingGap(EInvoicingGapType::ReasonDiffers, 'u', 'FA-2 · Scierie', null, 'motif TX_TVA_ERR', 'motif DEST_ERR')));
        self::assertSame('Transactions du 11/12/2026 au 20/12/2026 : e-reporting non déposé (échéance le 30/12/2026)', GapSentences::einvoicing(new EInvoicingGap(EInvoicingGapType::PeriodNotFiled, 'u', 'Transactions du 11/12/2026 au 20/12/2026', null, 'échéance le 30/12/2026')));
        self::assertSame('Transactions du 01/12/2026 au 10/12/2026 : Vente FV-10, catégorie PS au lieu de LB', GapSentences::einvoicing(new EInvoicingGap(EInvoicingGapType::Category, 'u', 'Transactions du 01/12/2026 au 10/12/2026', 'Vente FV-10', 'LB', 'PS')));
        $gap = new EInvoicingGap(EInvoicingGapType::Amount, 'u', 'S', 'L', 'a', 'b');
        self::assertSame($gap->signature(), (new EInvoicingGap(EInvoicingGapType::Amount, 'v', 'S', 'L', 'a', 'b'))->signature(), 'the same error in two copies');
        self::assertNotSame($gap->signature(), (new EInvoicingGap(EInvoicingGapType::Amount, 'u', 'S', 'L', 'a', 'c'))->signature());
    }

    /**
     * @param list<EInvoicingGap> $gaps
     *
     * @return list<array{string, ?string, string, ?string, ?string, ?string}>
     */
    private static function rows(array $gaps): array
    {
        return array_map(static fn (EInvoicingGap $gap): array => [$gap->type->value, $gap->unit, $gap->subject, $gap->line, $gap->expected, $gap->found], $gaps);
    }

    /**
     * @param list<array{number: string, customer: string, rejected: ?string, closed: bool, cancelled: bool}>           $issued
     * @param list<array{number: string, seller: string, supplier: string, answer: ?int, reason: ?string}>              $received
     * @param list<FilingFact>                                                                                          $filings
     *
     * @return Facts
     */
    private static function facts(array $issued = [], array $received = [], array $filings = []): array
    {
        return ['issued' => $issued, 'received' => $received, 'filings' => $filings];
    }

    /** @return array{number: string, customer: string, rejected: ?string, closed: bool, cancelled: bool} */
    private static function issued(string $number, string $customer, ?string $rejected = null, bool $closed = false, bool $cancelled = false): array
    {
        return ['number' => $number, 'customer' => $customer, 'rejected' => $rejected, 'closed' => $closed, 'cancelled' => $cancelled];
    }

    /** @return array{number: string, seller: string, supplier: string, answer: ?int, reason: ?string} */
    private static function received(string $number, string $seller, ?int $answer, ?string $reason = null): array
    {
        return ['number' => $number, 'seller' => $seller, 'supplier' => 'Fournisseur '.$seller, 'answer' => $answer, 'reason' => $reason];
    }

    /** @return array{day: string, category: string, rate: string, base: int, vat: int} */
    private static function b2c(string $day, string $category, string $rate, int $base, int $vat): array
    {
        return ['day' => $day, 'category' => $category, 'rate' => $rate, 'base' => $base, 'vat' => $vat];
    }

    /**
     * @param list<array{day: string, category: string, rate: string, base: int, vat: int}>                           $b2c
     * @param list<array{direction: string, number: string, date: string, category: ?string, base: int, vat: int}>   $international
     * @param list<array{day: string, rate: string, amount: int}>                                                     $b2cPayments
     * @param list<array{number: string, paidOn: string, amount: int}>                                                $payments
     *
     * @return FilingFact
     */
    private static function filing(string $number, string $kind, string $start, string $end, string $filedOn, string $dueOn, array $b2c = [], array $international = [], array $b2cPayments = [], array $payments = []): array
    {
        return ['number' => $number, 'kind' => $kind, 'start' => $start, 'end' => $end, 'filedOn' => $filedOn, 'dueOn' => $dueOn, 'b2c' => $b2c, 'international' => $international, 'b2cPayments' => $b2cPayments, 'internationalPayments' => $payments];
    }
}
