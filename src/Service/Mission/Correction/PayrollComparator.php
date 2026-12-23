<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Service\Payroll\Employee\EmployeeFacts;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The payroll of a student's copy against the answer key (lot 9, step 9A.12; conception § 16.4), pure: for each employee
 * the answer key changed (EmployeeFacts::outside()), the points it carries - the level given (compared exactly), the
 * trial period written (spaces and case aside), the notice retained (the day notified and the contract's last day) and
 * the indemnity of the last payslip validated (to the cent). The employee is found by matricule, else by name: a hire
 * may take another matricule. No tolerance beyond the payroll's (§ 16.4).
 *
 * @phpstan-import-type EmployeeFact from EmployeeFacts
 * @phpstan-import-type ExitFact from EmployeeFacts
 */
final class PayrollComparator
{
    /**
     * @param list<EmployeeFact> $expected  the answer key's, each field it did not change null
     * @param list<EmployeeFact> $submitted the student's copy, whole
     */
    public static function compare(array $expected, array $submitted): PayrollComparison
    {
        $byNumber = [];
        $byName = [];
        foreach ($submitted as $fact) {
            $byNumber[$fact['number']] = $fact;
            $byName[self::name($fact['name'])] ??= $fact;
        }
        $gaps = [];
        $points = 0;
        $faulty = 0;
        foreach ($expected as $fact) {
            $who = $fact['number'].' '.$fact['name'];
            $found = $byNumber[$fact['number']] ?? null;
            if (null === $found || self::name($found['name']) !== self::name($fact['name'])) {
                $found = $byName[self::name($fact['name'])] ?? $found;
            }
            $compared = self::points($fact, $found);
            $points += \count($compared);
            if (null === $found) {
                $gaps[] = new PayrollGap($who, 'employee', $fact['name'], null);
                $faulty += \count($compared);
                continue;
            }
            foreach ($compared as $point => [$want, $have, $same]) {
                if (!$same) {
                    $gaps[] = new PayrollGap($who, $point, $want, $have);
                    ++$faulty;
                }
            }
        }

        return new PayrollComparison($gaps, $points, $points - $faulty);
    }

    /**
     * The points the answer key carries for one employee, each with what was expected and found in words and whether
     * they agree.
     *
     * @param EmployeeFact      $expected
     * @param EmployeeFact|null $found
     *
     * @return array<string, array{0: string, 1: ?string, 2: bool}>
     */
    private static function points(array $expected, ?array $found): array
    {
        $points = [];
        if (null !== $expected['level']) {
            $points['level'] = [$expected['level'], $found['level'] ?? null, $expected['level'] === ($found['level'] ?? null)];
        }
        $modality = $expected['modality'] ?? null;
        if (null !== $modality) {
            $points['modality'] = [$modality, $found['modality'] ?? null, $modality === ($found['modality'] ?? null)];
        }
        if (null !== $expected['trialPeriod']) {
            $have = $found['trialPeriod'] ?? null;
            $points['trialPeriod'] = [$expected['trialPeriod'], $have, null !== $have && self::written($expected['trialPeriod']) === self::written($have)];
        }
        if (null !== $expected['exit']) {
            $have = $found['exit'] ?? null;
            $points['notice'] = [self::notice($expected['exit']), null === $have ? null : self::notice($have), null !== $have && $have['notifiedOn'] === $expected['exit']['notifiedOn'] && $have['exitOn'] === $expected['exit']['exitOn']];
        }
        if (null !== $expected['indemnity']) {
            $have = $found['indemnity'] ?? null;
            $points['indemnity'] = [FrenchFormat::amountInEuros(Money::cents($expected['indemnity'])), null === $have ? null : FrenchFormat::amountInEuros(Money::cents($have)), $have === $expected['indemnity']];
        }

        return $points;
    }

    /** @param ExitFact $exit */
    private static function notice(array $exit): string
    {
        $last = FrenchFormat::date(new \DateTimeImmutable($exit['exitOn']));

        return null === $exit['notifiedOn'] ? 'dernier jour le '.$last : \sprintf('notifié le %s, dernier jour le %s', FrenchFormat::date(new \DateTimeImmutable($exit['notifiedOn'])), $last);
    }

    private static function written(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($text)));
    }

    private static function name(string $name): string
    {
        return self::written($name);
    }
}
