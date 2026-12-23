<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Payroll\SocialFilingNature;
use App\Service\Payroll\Filing\SocialFilingFacts;
use App\Service\Shared\FrenchFormat;

/**
 * The social filings of a student's copy against the answer key's (lot 13, § 5.4), pure over the facts SocialFilingFacts
 * reads, the starting point left out on both sides:
 *
 * - the DSN of a month: filed or not, in time or not;
 * - an event: reported or not, in time or not, and each day typed. The employee is found by matricule, else by name (a
 *   hire may take another matricule); several events of one employee go first with the one of the same days.
 *
 * In time when its first filing was: a report made in time and corrected later is in time. The answer key's own lateness
 * makes the delay no gap. Never an amount: the payroll's entries say them, and one error does not count twice. A
 * rejection takes nothing away, a filing beyond the answer key is told without counting.
 *
 * @phpstan-import-type SocialFact from SocialFilingFacts
 */
final class SocialFilingComparator
{
    /**
     * @param list<SocialFact> $expected  what the answer key recorded, accepted filings alone
     * @param list<SocialFact> $submitted the student's, outside the starting point
     */
    public static function compare(array $expected, array $submitted): SocialFilingComparison
    {
        $accepted = array_filter($submitted, static fn (array $fact): bool => $fact['accepted']);
        $found = self::match($expected, $accepted);
        $gaps = [];
        $monthly = 0;
        foreach ($expected as $unit => $want) {
            $monthly += self::isMonthly($want) ? 1 : 0;
            array_push($gaps, ...self::gaps($unit, $want, isset($found[$unit]) ? $accepted[$found[$unit]] : null));
        }
        $named = static fn (array $facts): array => array_values(array_map(static fn (array $fact): array => ['number' => $fact['number'], 'subject' => SocialFilingFacts::subject($fact)], $facts));

        return new SocialFilingComparison(
            $gaps,
            $monthly,
            \count($expected) - $monthly,
            $named(array_diff_key($accepted, array_flip($found))),
            $named(array_filter($submitted, static fn (array $fact): bool => !$fact['accepted'])),
        );
    }

    /**
     * The student's filing each expected one is compared with, the surest likeness first.
     *
     * @param list<SocialFact>       $expected
     * @param array<int, SocialFact> $submitted
     *
     * @return array<int, int> by rank of the expected filing
     */
    private static function match(array $expected, array $submitted): array
    {
        $sameNumber = static fn (array $want, array $have): bool => $want['employee'] === $have['employee'];
        $sameName = static fn (array $want, array $have): bool => null !== $want['name'] && null !== $have['name'] && self::name($want['name']) === self::name($have['name']);
        $likenesses = [
            static fn (array $want, array $have): bool => self::isMonthly($want) && $want['month'] === $have['month'],
            static fn (array $want, array $have): bool => $sameNumber($want, $have) && $sameName($want, $have) && $want['dates'] === $have['dates'],
            static fn (array $want, array $have): bool => $sameName($want, $have) && $want['dates'] === $have['dates'],
            static fn (array $want, array $have): bool => $sameNumber($want, $have) && $sameName($want, $have),
            $sameName,
            $sameNumber,
        ];
        $found = [];
        foreach ($likenesses as $rank => $isAlike) {
            foreach ($expected as $unit => $want) {
                if (isset($found[$unit]) || (0 !== $rank && self::isMonthly($want))) {
                    continue;
                }
                foreach ($submitted as $key => $have) {
                    if ($want['nature'] === $have['nature'] && !\in_array($key, $found, true) && $isAlike($want, $have)) {
                        $found[$unit] = $key;
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param SocialFact      $want
     * @param SocialFact|null $have
     *
     * @return list<SocialFilingGap>
     */
    private static function gaps(int $unit, array $want, ?array $have): array
    {
        $isEvent = !self::isMonthly($want);
        $subject = SocialFilingFacts::subject($want);
        if (null === $have) {
            return [null === $want['start']
                ? new SocialFilingGap($unit, $isEvent, $subject, 'missing', 'échéance le '.self::day($want['dueOn']), null)
                : new SocialFilingGap($unit, $isEvent, $subject, 'kept', 'un dépôt qui le remplace', $want['start'])];
        }
        $gaps = [];
        if (self::isInTime($want) && !self::isInTime($have)) {
            $gaps[] = new SocialFilingGap($unit, $isEvent, $subject, 'late', 'échéance le '.self::day($have['dueOn']), 'le '.self::day(self::firstFiledOn($have)));
        }
        foreach ($want['dates'] as $field => $day) {
            $typed = $have['dates'][$field] ?? null;
            if ($typed !== $day) {
                $gaps[] = new SocialFilingGap($unit, $isEvent, $subject, $field, null === $day ? null : self::day($day), null === $typed ? null : self::day($typed));
            }
        }

        return $gaps;
    }

    /** @param SocialFact $fact */
    private static function isMonthly(array $fact): bool
    {
        return SocialFilingNature::Monthly->value === $fact['nature'];
    }

    /** @param SocialFact $fact */
    private static function isInTime(array $fact): bool
    {
        return self::firstFiledOn($fact) <= $fact['dueOn'];
    }

    /** @param SocialFact $fact */
    private static function firstFiledOn(array $fact): string
    {
        return min([$fact['filedOn'], ...array_values($fact['replaces'])]);
    }

    private static function day(string $day): string
    {
        return FrenchFormat::date(new \DateTimeImmutable($day));
    }

    private static function name(string $name): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($name)));
    }
}
