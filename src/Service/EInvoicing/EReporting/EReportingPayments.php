<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\EInvoicing\Platform\PaymentByRate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The payments a period transmits (lot 6, step 6.3i, pure; plan, donnees/facture-electronique/e-reporting.yaml,
 * `payment_data`): only the invoices whose VAT is due on receipt, and nothing when the dossier opted for the
 * debits (VatSettings); never an invoice deposited on the platform, whose status 212 Encaissée transmits its
 * payments.
 *
 * - each payment is split by rate as a 212 would split it (PaymentByRate: in proportion to the invoice's totals
 *   including tax by rate, what the earlier payments of the invoice took deducted), in the order received;
 * - **B2C**, a private customer's invoices, aggregated by day of receipt and by rate;
 * - **B2B international**, a professional established outside France: invoice by invoice, by day of receipt;
 * - a professional established in France is out of scope.
 *
 * Only the payments received between `$from` and `$to` are transmitted; the earlier ones count for the split.
 */
final class EReportingPayments
{
    /** @param list<EReportingPaidInvoice> $invoices */
    public static function of(array $invoices, \DateTimeImmutable $from, \DateTimeImmutable $to, string $siren, bool $debitsOption): EReportingContent
    {
        if ($debitsOption) {
            return new EReportingContent($siren, $debitsOption, [], []);
        }
        /** @var array<string, array{day: \DateTimeImmutable, rate: string, amount: Money, sources: list<array{id: ?int, number: string}>}> $buckets */
        $buckets = [];
        /** @var array<string, EReportingPaymentLine> $international */
        $international = [];
        foreach ($invoices as $invoice) {
            if ($invoice->deposited || (!$invoice->individual && $invoice->isDomestic())) {
                continue;
            }
            foreach (self::received($invoice, $from, $to) as [$paidOn, $shares]) {
                if ($invoice->individual) {
                    foreach ($shares as $rate => $share) {
                        $key = $paidOn->format('Y-m-d').'|'.$rate;
                        $bucket = $buckets[$key] ?? ['day' => $paidOn, 'rate' => (string) $rate, 'amount' => Money::zero(), 'sources' => []];
                        $bucket['amount'] = $bucket['amount']->plus($share);
                        if (!\in_array($invoice->number, array_column($bucket['sources'], 'number'), true)) {
                            $bucket['sources'][] = ['id' => $invoice->id, 'number' => $invoice->number];
                        }
                        $buckets[$key] = $bucket;
                    }
                    continue;
                }
                $key = $invoice->number.'|'.$paidOn->format('Y-m-d');
                $byRate = isset($international[$key]) ? $international[$key]->byRate : [];
                foreach ($shares as $rate => $share) {
                    $byRate[(string) $rate] = ($byRate[(string) $rate] ?? Money::zero())->plus($share);
                }
                $international[$key] = new EReportingPaymentLine($invoice->id, $invoice->number, $invoice->date, $paidOn, $invoice->customer, $invoice->country, self::filled($invoice->vatNumber), $byRate, $invoice->totalsByRate);
            }
        }
        uasort($buckets, static fn (array $a, array $b): int => $a['day'] <=> $b['day'] ?: BigDecimal::of($b['rate'])->compareTo(BigDecimal::of($a['rate'])));
        $lines = array_values($international);
        usort($lines, static fn (EReportingPaymentLine $a, EReportingPaymentLine $b): int => [$a->paidOn, $a->number] <=> [$b->paidOn, $b->number]);

        return new EReportingContent(
            $siren,
            $debitsOption,
            [],
            [],
            b2cPayments: array_values(array_map(static fn (array $bucket): EReportingB2cPaymentLine => new EReportingB2cPaymentLine($bucket['day'], $bucket['rate'], $bucket['amount'], $bucket['sources']), $buckets)),
            internationalPayments: $lines,
        );
    }

    /**
     * An invoice's payments received in the span, each split by rate - the payments before it deducted.
     *
     * @return list<array{\DateTimeImmutable, array<string, Money>}>
     */
    public static function received(EReportingPaidInvoice $invoice, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $payments = $invoice->payments;
        usort($payments, static fn (array $a, array $b): int => $a['paidOn'] <=> $b['paidOn']);
        $collected = [];
        $received = [];
        foreach ($payments as $payment) {
            $shares = PaymentByRate::split($payment['amount'], $invoice->totalsByRate, $collected);
            foreach ($shares as $rate => $share) {
                $collected[(string) $rate] = ($collected[(string) $rate] ?? Money::zero())->plus($share);
            }
            if ($payment['paidOn'] >= $from && $payment['paidOn'] <= $to && [] !== $shares) {
                $received[] = [$payment['paidOn'], $shares];
            }
        }

        return $received;
    }

    private static function filled(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}
