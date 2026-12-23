<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Mission\EInvoicingGapType;
use App\Service\EInvoicing\EInvoicingFacts;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * A student's electronic invoicing against the answer key's (lot 6, step 6.3j2; conception § 6, « même mécanisme
 * pour une déclaration, ligne par ligne »), a pure function over the facts EInvoicingFacts reads:
 *
 * - **invoices issued**: an expected invoice pairs with the student's of the same number, else with one of the same
 *   customer; unpaired, it was not deposited. A paired one rejected by the platform (213) where the answer key's was
 *   not is a gap, and so is any invoice refused or rejected without its internal cancellation credit note. An
 *   invoice deposited beyond the answer key is a gap unless it replaces one of that customer the student cancelled;
 * - **what follows an invoice** (step 12.2; nothing where the answer key or the reading does not hold it, so a record of
 *   before says what it said): an invoice of before the mission the answer key cancelled and the student did not, a 209
 *   « Complétée » not sent, and each payment declared (212) - missing, of another amount or day, or in excess. The invoice
 *   is found as above, the student's own number included;
 * - **invoices received**: by number and seller, the buyer's answer the answer key gave - missing, another one, or
 *   a refusal on another motive (a gap told, the teacher decides);
 * - **e-reporting**: period by period (the latest accepted transmission of each), not filed, filed after its
 *   deadline where the answer key met it, then line by line - a line of the same key with another amount; a line moved to another day or put
 *   in another category with the same amounts; a line missing, a line in excess.
 *
 * @phpstan-import-type Facts from EInvoicingFacts
 * @phpstan-import-type IssuedFact from EInvoicingFacts
 * @phpstan-import-type ReceivedFact from EInvoicingFacts
 * @phpstan-import-type CollectionFact from EInvoicingFacts
 * @phpstan-import-type FilingFact from EInvoicingFacts
 */
final class EInvoicingComparator
{
    /**
     * @param Facts $expected the answer key's
     * @param Facts $submitted the student's
     */
    public static function compare(array $expected, array $submitted): EInvoicingComparison
    {
        $answered = array_values(array_filter($expected['received'], static fn (array $one): bool => null !== $one['answer']));
        $periods = self::latestByPeriod($expected['filings']);

        [$pairs, $left] = self::pairInvoices($expected['issued'], $submitted['issued']);
        $counts = [];
        foreach (['cancelled' => self::toCancel($expected), 'completed' => $expected['completed'] ?? [], 'collected' => $expected['collected'] ?? []] as $part => $things) {
            if ([] !== $things && isset($submitted[$part])) {
                $counts[$part] = \count($things);
            }
        }

        return new EInvoicingComparison(
            [...self::issued($expected['issued'], $submitted['issued'], $pairs, $left), ...self::followed($expected, $submitted, $pairs), ...self::received($answered, $submitted['received']), ...self::filings($periods, self::latestByPeriod($submitted['filings']))],
            ['issued' => \count($expected['issued']), 'received' => \count($answered), 'filings' => \count($periods)] + $counts,
        );
    }

    /**
     * The invoices the answer key cancelled that it had not deposited itself: those of before the mission.
     *
     * @param Facts $expected
     *
     * @return list<array{key: string, number: string, customer: string}>
     */
    private static function toCancel(array $expected): array
    {
        $deposited = array_flip(array_column($expected['issued'], 'number'));

        return array_values(array_filter($expected['cancelled'] ?? [], static fn (array $one): bool => !isset($deposited[$one['number']])));
    }

    /**
     * What followed the invoices: cancelled, completed, collected (step 12.2).
     *
     * @param Facts           $expected
     * @param Facts           $submitted
     * @param array<int, int> $pairs     expected invoice => the student's
     *
     * @return list<EInvoicingGap>
     */
    private static function followed(array $expected, array $submitted, array $pairs): array
    {
        // The student's number of an invoice => the answer key's.
        $names = [];
        foreach ($pairs as $i => $j) {
            $names[$submitted['issued'][$j]['number']] = $expected['issued'][$i]['number'];
        }
        $gaps = [];
        foreach (['cancelled' => EInvoicingGapType::NotCancelled, 'completed' => EInvoicingGapType::NotCompleted] as $part => $type) {
            if (!isset($submitted[$part])) {
                continue;
            }
            $mine = array_count_values(array_map(static fn (array $one): string => $names[$one['number']] ?? $one['number'], $submitted[$part]));
            foreach ('cancelled' === $part ? self::toCancel($expected) : $expected['completed'] ?? [] as $one) {
                if (0 === ($mine[$one['number']] ?? 0)) {
                    $gaps[] = new EInvoicingGap($type, $part.'|'.$one['key'], self::invoice($one['number'], $one['customer']));
                    continue;
                }
                --$mine[$one['number']];
            }
        }
        if (!isset($expected['collected'], $submitted['collected'])) {
            return $gaps;
        }

        return [...$gaps, ...self::collected($expected['collected'], $submitted['collected'], $names)];
    }

    /**
     * The payments declared, paired within an invoice: the same one, else the same amount on another day, else another amount.
     *
     * @param list<CollectionFact>  $expected
     * @param list<CollectionFact>  $submitted
     * @param array<string, string> $names     the student's number of an invoice => the answer key's
     *
     * @return list<EInvoicingGap>
     */
    private static function collected(array $expected, array $submitted, array $names): array
    {
        $number = static fn (array $one): string => $names[$one['number']] ?? $one['number'];
        $sum = static fn (array $one): string => json_encode($one['amounts'], \JSON_THROW_ON_ERROR);
        $line = static fn (array $one): string => 'Encaissement du '.self::day($one['paidOn']);
        // The answer key's own numbers are not translated: a student's number may be another invoice's there.
        $theirs = array_map(static fn (array $one): array => ['number' => $number($one)] + $one, $submitted);
        [, $expected, $theirs] = self::pair($expected, $theirs, static fn (array $one): string => $one['number'].'|'.$one['paidOn'].'|'.$sum($one));
        $gaps = [];
        [$moved, $expected, $theirs] = self::pair($expected, $theirs, static fn (array $one): string => $one['number'].'|'.$sum($one));
        foreach ($moved as [$wanted, $mine]) {
            $gaps[] = new EInvoicingGap(EInvoicingGapType::Day, 'collected|'.$wanted['key'], self::invoice($wanted['number'], $wanted['customer']), $line($wanted), self::day($wanted['paidOn']), self::day($mine['paidOn']));
        }
        [$changed, $expected, $theirs] = self::pair($expected, $theirs, static fn (array $one): string => $one['number']);
        foreach ($changed as [$wanted, $mine]) {
            $gaps[] = new EInvoicingGap(EInvoicingGapType::Amount, 'collected|'.$wanted['key'], self::invoice($wanted['number'], $wanted['customer']), $line($wanted), self::amounts($wanted['amounts']), self::amounts($mine['amounts']));
        }
        foreach ($expected as $wanted) {
            $gaps[] = new EInvoicingGap(EInvoicingGapType::NotCollected, 'collected|'.$wanted['key'], self::invoice($wanted['number'], $wanted['customer']), $line($wanted), self::amounts($wanted['amounts']));
        }
        foreach ($theirs as $mine) {
            $gaps[] = new EInvoicingGap(EInvoicingGapType::ExtraCollection, null, self::invoice($mine['number'], $mine['customer']), $line($mine), null, self::amounts($mine['amounts']));
        }

        return $gaps;
    }

    /**
     * Each expected invoice with the student's: the same number first, then the same customer.
     *
     * @param list<IssuedFact> $expected
     * @param list<IssuedFact> $submitted
     *
     * @return array{array<int, int>, array<int, int>} expected => submitted, and the submitted left alone
     */
    private static function pairInvoices(array $expected, array $submitted): array
    {
        $pairs = [];
        $left = array_keys($submitted);
        foreach ([true, false] as $byNumber) {
            foreach ($expected as $i => $invoice) {
                if (isset($pairs[$i])) {
                    continue;
                }
                foreach ($left as $k => $j) {
                    if ($byNumber ? $submitted[$j]['number'] === $invoice['number'] : $submitted[$j]['customer'] === $invoice['customer']) {
                        $pairs[$i] = $j;
                        unset($left[$k]);
                        break;
                    }
                }
            }
        }

        return [$pairs, $left];
    }

    /**
     * @param list<IssuedFact> $expected
     * @param list<IssuedFact> $submitted
     * @param array<int, int>  $pairs     expected => submitted
     * @param array<int, int>  $left      the submitted no expected one pairs with
     *
     * @return list<EInvoicingGap>
     */
    private static function issued(array $expected, array $submitted, array $pairs, array $left): array
    {
        $gaps = [];
        foreach ($expected as $i => $invoice) {
            $unit = 'issued|'.$invoice['number'];
            $mine = isset($pairs[$i]) ? $submitted[$pairs[$i]] : null;
            if (null === $mine) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::NotDeposited, $unit, self::invoice($invoice['number'], $invoice['customer']));
                continue;
            }
            $subject = self::invoice($mine['number'], $mine['customer']);
            if (null !== $mine['rejected'] && null === $invoice['rejected']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::Rejected, $unit, $subject, null, null, self::motive($mine['rejected']));
            }
            if ($mine['closed'] && !$mine['cancelled']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::NotCancelled, $unit, $subject);
            }
        }

        // A cancelled invoice is replaced by a new one to the same customer: one deposit beyond the answer key each.
        $replaceable = [];
        foreach ($submitted as $one) {
            if ($one['closed'] && $one['cancelled']) {
                $replaceable[$one['customer']] = ($replaceable[$one['customer']] ?? 0) + 1;
            }
        }
        foreach ($left as $j) {
            $mine = $submitted[$j];
            $subject = self::invoice($mine['number'], $mine['customer']);
            if (($replaceable[$mine['customer']] ?? 0) > 0 && !$mine['closed']) {
                --$replaceable[$mine['customer']];
            } else {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::ExtraDeposit, null, $subject);
            }
            if ($mine['closed'] && !$mine['cancelled']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::NotCancelled, null, $subject);
            }
        }

        return $gaps;
    }

    /**
     * @param list<ReceivedFact> $expected the ones the answer key answered
     * @param list<ReceivedFact> $submitted
     *
     * @return list<EInvoicingGap>
     */
    private static function received(array $expected, array $submitted): array
    {
        $mine = [];
        foreach ($submitted as $one) {
            $mine[$one['number'].'|'.$one['seller']] = $one;
        }
        $gaps = [];
        foreach ($expected as $invoice) {
            $key = $invoice['number'].'|'.$invoice['seller'];
            $unit = 'received|'.$key;
            $subject = self::invoice($invoice['number'], $invoice['supplier']);
            $found = $mine[$key] ?? null;
            $wanted = self::answer($invoice['answer'], $invoice['reason']);
            if (null === $found || null === $found['answer']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::AnswerMissing, $unit, $subject, null, $wanted);
            } elseif ($found['answer'] !== $invoice['answer']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::AnswerDiffers, $unit, $subject, null, $wanted, self::answer($found['answer'], $found['reason']));
            } elseif ($found['reason'] !== $invoice['reason']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::ReasonDiffers, $unit, $subject, null, self::motive($invoice['reason']), self::motive($found['reason']));
            }
        }

        return $gaps;
    }

    /**
     * @param array<string, FilingFact> $expected  by kind and period start
     * @param array<string, FilingFact> $submitted
     *
     * @return list<EInvoicingGap>
     */
    private static function filings(array $expected, array $submitted): array
    {
        $gaps = [];
        foreach ($expected as $key => $period) {
            $unit = 'filings|'.$key;
            $subject = (EReportingKind::tryFrom($period['kind'])?->label() ?? $period['kind']).' du '.self::day($period['start']).' au '.self::day($period['end']);
            $mine = $submitted[$key] ?? null;
            if (null === $mine) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::PeriodNotFiled, $unit, $subject, null, 'échéance le '.self::day($period['dueOn']));
                continue;
            }
            // A deadline already passed when the answer key files (the mission's own date) is held against nobody.
            if ($mine['filedOn'] > $mine['dueOn'] && $period['filedOn'] <= $period['dueOn']) {
                $gaps[] = new EInvoicingGap(EInvoicingGapType::PeriodLate, $unit, $subject, null, self::day($mine['dueOn']), self::day($mine['filedOn']));
            }
            $lines = [];
            array_push($lines, ...self::b2c($period['b2c'], $mine['b2c']));
            array_push($lines, ...self::international($period['international'], $mine['international']));
            array_push($lines, ...self::b2cPayments($period['b2cPayments'], $mine['b2cPayments']));
            array_push($lines, ...self::payments($period['internationalPayments'], $mine['internationalPayments']));
            foreach ($lines as [$type, $line, $wanted, $found]) {
                $gaps[] = new EInvoicingGap($type, $unit, $subject, $line, $wanted, $found);
            }
        }

        return $gaps;
    }

    /**
     * The B2C lines, by day, category and rate.
     *
     * @param list<array{day: string, category: string, rate: string, base: int, vat: int}> $expected
     * @param list<array{day: string, category: string, rate: string, base: int, vat: int}> $submitted
     *
     * @return list<array{EInvoicingGapType, string, ?string, ?string}>
     */
    private static function b2c(array $expected, array $submitted): array
    {
        $label = static fn (array $line): string => 'B2C '.self::day($line['day']).' · '.$line['category'].' · '.self::rate($line['rate']);
        $amounts = static fn (array $line): string => self::amount($line['base']).' HT, '.self::amount($line['vat']).' TVA';
        [$pairs, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['day'].'|'.$line['category'].'|'.$line['rate']);
        $gaps = [];
        foreach ($pairs as [$wanted, $mine]) {
            if ($wanted['base'] !== $mine['base'] || $wanted['vat'] !== $mine['vat']) {
                $gaps[] = [EInvoicingGapType::Amount, $label($wanted), $amounts($wanted), $amounts($mine)];
            }
        }
        // Same amounts on another day, then in another category.
        [$moved, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['category'].'|'.$line['rate'].'|'.$line['base'].'|'.$line['vat']);
        foreach ($moved as [$wanted, $mine]) {
            $gaps[] = [EInvoicingGapType::Day, $label($wanted), self::day($wanted['day']), self::day($mine['day'])];
        }
        [$moved, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['day'].'|'.$line['rate'].'|'.$line['base'].'|'.$line['vat']);
        foreach ($moved as [$wanted, $mine]) {
            $gaps[] = [EInvoicingGapType::Category, $label($wanted), $wanted['category'], $mine['category']];
        }

        return [...$gaps, ...self::leftOver($expected, $submitted, $label, $amounts)];
    }

    /**
     * The invoices with professionals established abroad, by direction and number.
     *
     * @param list<array{direction: string, number: string, date: string, category: ?string, base: int, vat: int}> $expected
     * @param list<array{direction: string, number: string, date: string, category: ?string, base: int, vat: int}> $submitted
     *
     * @return list<array{EInvoicingGapType, string, ?string, ?string}>
     */
    private static function international(array $expected, array $submitted): array
    {
        $label = static fn (array $line): string => (EReportingInternationalLine::PURCHASE === $line['direction'] ? 'Achat ' : 'Vente ').$line['number'];
        $amounts = static fn (array $line): string => self::amount($line['base']).' HT, '.self::amount($line['vat']).' TVA';
        [$pairs, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['direction'].'|'.$line['number']);
        $gaps = [];
        foreach ($pairs as [$wanted, $mine]) {
            if ($wanted['category'] !== $mine['category']) {
                $gaps[] = [EInvoicingGapType::Category, $label($wanted), $wanted['category'] ?? 'aucune', $mine['category'] ?? 'aucune'];
            }
            if ($wanted['date'] !== $mine['date']) {
                $gaps[] = [EInvoicingGapType::Day, $label($wanted), self::day($wanted['date']), self::day($mine['date'])];
            }
            if ($wanted['base'] !== $mine['base'] || $wanted['vat'] !== $mine['vat']) {
                $gaps[] = [EInvoicingGapType::Amount, $label($wanted), $amounts($wanted), $amounts($mine)];
            }
        }

        return [...$gaps, ...self::leftOver($expected, $submitted, $label, $amounts)];
    }

    /**
     * The B2C payments, by day of receipt and rate.
     *
     * @param list<array{day: string, rate: string, amount: int}> $expected
     * @param list<array{day: string, rate: string, amount: int}> $submitted
     *
     * @return list<array{EInvoicingGapType, string, ?string, ?string}>
     */
    private static function b2cPayments(array $expected, array $submitted): array
    {
        $label = static fn (array $line): string => 'Encaissements B2C '.self::day($line['day']).' · '.self::rate($line['rate']);
        $amount = static fn (array $line): string => self::amount($line['amount']);
        [$pairs, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['day'].'|'.$line['rate']);
        $gaps = [];
        foreach ($pairs as [$wanted, $mine]) {
            if ($wanted['amount'] !== $mine['amount']) {
                $gaps[] = [EInvoicingGapType::Amount, $label($wanted), $amount($wanted), $amount($mine)];
            }
        }
        [$moved, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['rate'].'|'.$line['amount']);
        foreach ($moved as [$wanted, $mine]) {
            $gaps[] = [EInvoicingGapType::Day, $label($wanted), self::day($wanted['day']), self::day($mine['day'])];
        }

        return [...$gaps, ...self::leftOver($expected, $submitted, $label, $amount)];
    }

    /**
     * The payments of invoices to professionals established abroad, by invoice and day of receipt.
     *
     * @param list<array{number: string, paidOn: string, amount: int}> $expected
     * @param list<array{number: string, paidOn: string, amount: int}> $submitted
     *
     * @return list<array{EInvoicingGapType, string, ?string, ?string}>
     */
    private static function payments(array $expected, array $submitted): array
    {
        $label = static fn (array $line): string => 'Paiement '.$line['number'].' du '.self::day($line['paidOn']);
        $amount = static fn (array $line): string => self::amount($line['amount']);
        [$pairs, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['number'].'|'.$line['paidOn']);
        $gaps = [];
        foreach ($pairs as [$wanted, $mine]) {
            if ($wanted['amount'] !== $mine['amount']) {
                $gaps[] = [EInvoicingGapType::Amount, $label($wanted), $amount($wanted), $amount($mine)];
            }
        }
        [$moved, $expected, $submitted] = self::pair($expected, $submitted, static fn (array $line): string => $line['number'].'|'.$line['amount']);
        foreach ($moved as [$wanted, $mine]) {
            $gaps[] = [EInvoicingGapType::Day, $label($wanted), self::day($wanted['paidOn']), self::day($mine['paidOn'])];
        }

        return [...$gaps, ...self::leftOver($expected, $submitted, $label, $amount)];
    }

    /**
     * Lines of the same key paired one to one, in order; what is left on each side.
     *
     * @template L of array
     *
     * @param list<L>             $expected
     * @param list<L>             $submitted
     * @param \Closure(L): string $key
     *
     * @return array{list<array{L, L}>, list<L>, list<L>}
     */
    private static function pair(array $expected, array $submitted, \Closure $key): array
    {
        $byKey = [];
        foreach ($submitted as $j => $line) {
            $byKey[$key($line)][] = $j;
        }
        $pairs = [];
        $leftExpected = [];
        foreach ($expected as $line) {
            $k = $key($line);
            $j = [] === ($byKey[$k] ?? []) ? null : array_shift($byKey[$k]);
            if (null === $j) {
                $leftExpected[] = $line;
                continue;
            }
            $pairs[] = [$line, $submitted[$j]];
            unset($submitted[$j]);
        }

        return [$pairs, $leftExpected, array_values($submitted)];
    }

    /**
     * @template L of array
     *
     * @param list<L>             $expected
     * @param list<L>             $submitted
     * @param \Closure(L): string $label
     * @param \Closure(L): string $amounts
     *
     * @return list<array{EInvoicingGapType, string, ?string, ?string}>
     */
    private static function leftOver(array $expected, array $submitted, \Closure $label, \Closure $amounts): array
    {
        $gaps = [];
        foreach ($expected as $line) {
            $gaps[] = [EInvoicingGapType::MissingLine, $label($line), $amounts($line), null];
        }
        foreach ($submitted as $line) {
            $gaps[] = [EInvoicingGapType::ExtraLine, $label($line), null, $amounts($line)];
        }

        return $gaps;
    }

    /**
     * Each period's latest accepted transmission, by kind and start, in the order kind then start.
     *
     * @param list<FilingFact> $filings
     *
     * @return array<string, FilingFact>
     */
    private static function latestByPeriod(array $filings): array
    {
        $latest = [];
        foreach ($filings as $filing) {
            $latest[$filing['kind'].'|'.$filing['start']] = $filing;
        }
        ksort($latest);

        return $latest;
    }

    private static function invoice(string $number, string $party): string
    {
        return '' === $party ? $number : $number.' · '.$party;
    }

    private static function answer(?int $code, ?string $reason): string
    {
        $status = null === $code ? null : LifecycleStatus::tryFrom($code);

        return (null === $status ? (string) $code : $code.' '.$status->label()).(null === $reason ? '' : ', motif '.$reason);
    }

    private static function motive(?string $reason): string
    {
        return null === $reason || '' === $reason ? 'sans motif' : 'motif '.$reason;
    }

    private static function day(string $day): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return false === $date ? $day : FrenchFormat::date($date);
    }

    private static function rate(string $rate): string
    {
        return is_numeric($rate) ? FrenchFormat::percent($rate) : $rate;
    }

    /** @param array<array-key, int> $byRate « 780,00 », or each rate's when there are several */
    private static function amounts(array $byRate): string
    {
        if (1 === \count($byRate)) {
            return self::amount((int) array_sum($byRate));
        }
        $parts = [];
        foreach ($byRate as $rate => $cents) {
            $parts[] = self::amount($cents).' à '.self::rate((string) $rate);
        }

        return implode(' + ', $parts);
    }

    private static function amount(int $cents): string
    {
        return FrenchFormat::amount(Money::cents($cents));
    }
}
