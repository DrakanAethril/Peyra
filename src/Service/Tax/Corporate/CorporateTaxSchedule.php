<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;

/**
 * When the corporate tax is paid and how much (step 3.7a), pure:
 *
 * - the instalments fall on the millésime's dates (15 March, June, September, December) inside the
 *   exercise, four at most; none is due when the tax of reference - the last exercise closed - is under
 *   the millésime's threshold;
 * - each is the millésime's fraction (a quarter) of the tax of reference, rounded to the euro; the first
 *   is worked out on the exercise before (the last one's return is not filed yet in March) when its tax
 *   is known, then the second brings the first two to twice the fraction of the last exercise's tax
 *   (without that tax, every instalment is the fraction of the last one's);
 * - the balance (relevé 2572) is the exercise's tax less the instalments paid, due on the millésime's
 *   day of the fourth month after the closing, the fifth after a closing on 31 December;
 * - a date that falls on a Saturday, a Sunday or a public holiday is carried to the next working day.
 */
final class CorporateTaxSchedule
{
    /**
     * @param ?int $reference       the tax of the last exercise closed, in whole euros (null: not known)
     * @param ?int $referenceBefore the tax of the exercise before it (null: not known, the last one serves)
     *
     * @return list<TaxInstalment>
     */
    public static function instalments(CorporateTaxRules $rules, \DateTimeImmutable $start, \DateTimeImmutable $end, ?int $reference, ?int $referenceBefore): array
    {
        if (null === $reference || $reference < $rules->noInstalmentBelow) {
            return [];
        }
        $quarter = static fn (int $tax, int $times = 1): int => CorporateTaxRounding::whole(BigDecimal::of($tax)->multipliedBy($rules->instalmentFraction)->multipliedBy($times));
        $first = null === $referenceBefore ? $quarter($reference) : $quarter($referenceBefore);
        $instalments = [];
        foreach (self::dueDates($rules, $start, $end) as $index => $day) {
            $rank = $index + 1;
            [$amount, $basis] = match ($rank) {
                1 => [$first, null === $referenceBefore ? 'dernier exercice clos' : 'avant-dernier exercice clos'],
                2 => null === $referenceBefore ? [$quarter($reference), 'dernier exercice clos'] : [max(0, $quarter($reference, 2) - $first), 'dernier exercice clos, régularisation du premier acompte'],
                default => [$quarter($reference), 'dernier exercice clos'],
            };
            $instalments[] = new TaxInstalment($rank, $day, $amount, $basis);
        }

        return $instalments;
    }

    /** @return list<\DateTimeImmutable> the instalment dates inside the exercise, four at most */
    public static function dueDates(CorporateTaxRules $rules, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $days = [];
        for ($year = (int) $start->format('Y'); $year <= (int) $end->format('Y'); ++$year) {
            foreach ($rules->instalmentDates as $date) {
                $day = new \DateTimeImmutable(\sprintf('%04d-%02d-%02d', $year, $date['month'], $date['day']));
                if ($day >= $start && $day <= $end) {
                    // A deadline on a day off is carried to the next working day (review 3.9).
                    $days[] = WorkingDays::carried($day);
                }
            }
        }
        sort($days);

        return \array_slice($days, 0, 4);
    }

    public static function balanceDueOn(CorporateTaxRules $rules, \DateTimeImmutable $end): \DateTimeImmutable
    {
        $months = '12-31' === $end->format('m-d') ? $rules->balanceMonthsAfterDecemberClose : $rules->balanceMonthsAfterClose;
        $month = $end->modify('first day of this month')->modify(\sprintf('+%d months', $months));

        return WorkingDays::carried($month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($rules->balanceDay, (int) $month->format('t'))));
    }
}
