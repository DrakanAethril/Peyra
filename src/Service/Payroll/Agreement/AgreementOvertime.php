<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollRateSource;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Overtime under a convention that has its own bands (step 9B.5b; 787, art. 8.2.3.2: 10 % from the 36th to the 39th hour
 * of a week, the Code du travail's 25 % up to the 43rd and 50 % beyond), pure. Overtime is counted week by week, the
 * payslip by the month: split() shares the hours of each week among the rubriques that pay them, and control() says
 * when the month's hours cannot come from any weeks - hours at the legal rate while the first ones of their week are not
 * at the convention's. A part-time employee works complementary hours, which the clause does not touch.
 *
 * Step 9D.2: the structural hours of a contract (1979, 39 hours a week) are paid every month on a rubrique of their own; the
 * overtime entered comes after them, and the convention's bands go to the end of the week.
 */
final class AgreementOvertime
{
    /** The Code du travail's two bands, by the paths of `social.overtime.premium` (L3121-36). */
    public const string LEGAL_KEY = 'social.overtime.premium';
    public const string COMPLEMENTARY_KEY = 'social.overtime.complementary_premium';
    private const string LEGAL_FIRST = 'hours_36_to_43';
    private const string LEGAL_BEYOND = 'from_44';
    private const int LEGAL_FIRST_ENDS = 43;
    /** A week has no more hours than that beyond the 35th. */
    private const int MOST_WEEKLY_HOURS = 168;
    /** The rubrique of the structural hours, which a payslip's line names by its code alone. */
    public const string STRUCTURAL = '1105';

    /**
     * The hours of the weeks by band.
     *
     * @param list<BigDecimal> $weeks for each week, its hours beyond the 35th, or beyond the contract's (OvertimeBandsClause::$firstEnteredHour)
     *
     * @return array<string, BigDecimal> by path (« from_36 », « hours_36_to_43 », « from_44 »), only those that have some
     */
    public static function split(OvertimeBandsClause $clause, array $weeks): array
    {
        $bands = [];
        foreach ($clause->own as $path => $band) {
            $bands[$path] = [$band['from'], $band['to']];
        }
        $last = $clause->lastHour();
        if (null !== $last) {
            if ($last < self::LEGAL_FIRST_ENDS) {
                $bands[self::LEGAL_FIRST] = [$last + 1, self::LEGAL_FIRST_ENDS];
            }
            $bands[self::LEGAL_BEYOND] = [max($last, self::LEGAL_FIRST_ENDS) + 1, null];
        }
        $hours = [];
        foreach ($weeks as $week) {
            foreach ($bands as $path => [$from, $to]) {
                $from = max($from, $clause->firstEnteredHour);
                if (null !== $to && $to < $from) {
                    continue;
                }
                $before = $from - $clause->firstEnteredHour;
                $taken = $week->minus($before);
                if (null !== $to) {
                    $taken = BigDecimal::min($taken, $to - $from + 1);
                }
                if ($taken->isPositive()) {
                    $hours[$path] = ($hours[$path] ?? BigDecimal::zero())->plus($taken);
                }
            }
        }

        return $hours;
    }

    /**
     * split() on the plan's rubriques: the hours by code, every overtime code of the plan (a proposal replaces them all), and
     * the bands no rubrique of the plan pays.
     *
     * @param list<BigDecimal>      $weeks
     * @param list<PayrollItemSpec> $plan
     *
     * @return array{hours: array<string, BigDecimal>, codes: list<string>, missing: list<string>}
     */
    public static function hoursByCode(OvertimeBandsClause $clause, array $weeks, array $plan): array
    {
        $codes = [];
        foreach ($plan as $spec) {
            $path = self::bandOf($spec);
            if (null !== $path && (PayrollRateSource::Agreement !== $spec->employeeRate->getSource() || null !== $clause->rateOf($path))) {
                $codes[$path] ??= $spec->code;
            }
        }
        $hours = [];
        $missing = [];
        foreach (self::split($clause, $weeks) as $path => $quantity) {
            if (isset($codes[$path])) {
                $hours[$codes[$path]] = $quantity;
            } else {
                $missing[] = $path;
            }
        }

        return ['hours' => $hours, 'codes' => array_values($codes), 'missing' => $missing];
    }

    /**
     * The hours typed for the weeks (« 4 6 2,5 »: one number a week, its hours from `$firstHour` on), or why they do not read.
     *
     * @return array{weeks: list<BigDecimal>, error: ?string}
     */
    public static function weeks(string $typed, int $firstHour = OvertimeBandsClause::FIRST_HOUR): array
    {
        $weeks = [];
        foreach (preg_split('/[\s;+]+/u', trim($typed), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (1 !== preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/', $part)) {
                return ['weeks' => [], 'error' => 'Un nombre d’heures par semaine, séparés par des espaces : 4 6 2,5.'];
            }
            $week = BigDecimal::of(str_replace(',', '.', $part));
            if ($week->isGreaterThan(self::MOST_WEEKLY_HOURS - $firstHour + 1)) {
                return ['weeks' => [], 'error' => \sprintf('Une semaine n’a pas %s h au-delà de la %de.', FrenchFormat::quantity($week), $firstHour - 1)];
            }
            $weeks[] = $week;
        }

        return \count($weeks) > 6 ? ['weeks' => [], 'error' => 'Un mois a six semaines au plus.'] : ['weeks' => $weeks, 'error' => null];
    }

    /**
     * The check of the month's overtime on the « Contrôles » card; null without overtime, or without bands of the
     * convention's own.
     *
     * @param \DateTimeImmutable $month         any day of the month
     * @param BigDecimal|null    $contractHours the contract's monthly hours, which hold the structural ones
     *
     * @return array{fault: bool, text: string}|null
     */
    public static function control(AgreementTerms $terms, Payslip $payslip, bool $partTime, \DateTimeImmutable $month, ?BigDecimal $contractHours = null): ?array
    {
        $clause = $terms->overtimeBands();
        if (null === $clause || [] === $clause->own) {
            return null;
        }
        $zero = BigDecimal::zero();
        $own = $first = $beyond = $complementary = $zero;
        foreach ($payslip->rows as $row) {
            $source = $row->explanation->source;
            if (null === $source || null === $row->base) {
                continue;
            }
            if ($source->key === $terms->key(AgreementClauseType::OvertimeBands)) {
                $own = $own->plus($row->base);
            } elseif (self::LEGAL_KEY === $source->key && self::LEGAL_FIRST === $source->path) {
                $first = $first->plus($row->base);
            } elseif (self::LEGAL_KEY === $source->key) {
                $beyond = $beyond->plus($row->base);
            } elseif (self::COMPLEMENTARY_KEY === $source->key) {
                $complementary = $complementary->plus($row->base);
            }
        }
        $overtime = $own->plus($first)->plus($beyond);
        $hours = static fn (BigDecimal $quantity): string => FrenchFormat::quantity($quantity)."\u{a0}h";
        if ($partTime) {
            return $overtime->isZero() ? null : ['fault' => true, 'text' => \sprintf('%s supplémentaires pour un temps partiel : ce sont des heures complémentaires, que la convention ne majore pas à ce titre', $hours($overtime))];
        }
        if (!$complementary->isZero()) {
            return ['fault' => true, 'text' => \sprintf('%s complémentaires pour un temps plein : ce sont des heures supplémentaires', $hours($complementary))];
        }
        $structural = null === $contractHours ? $zero : $clause->structuralHoursOf($contractHours);
        if ($overtime->isZero() && $structural->isZero()) {
            return null;
        }
        $last = $clause->lastHour();
        if (null === $last) {
            return self::ownBands(null === $contractHours ? $clause : $clause->beyond($contractHours), $terms, $payslip, $month, $structural, $first->plus($beyond));
        }
        $width = $last - OvertimeBandsClause::FIRST_HOUR + 1;
        $legalWidth = max(0, self::LEGAL_FIRST_ENDS - $last);
        // The fewest weeks hours at the legal rate can come from, each full in the bands before.
        $weeksBeyond = $beyond->isZero() ? 0 : 1;
        $weeks = 0 === $legalWidth ? $weeksBeyond : max($weeksBeyond, $first->dividedBy($legalWidth, 0, RoundingMode::Ceiling)->toInt());
        $needed = $width * $weeks;
        if ($own->isLessThan($needed)) {
            return ['fault' => true, 'text' => \sprintf('Heures supplémentaires : %s au taux légal et %s au taux de la convention (IDCC %s), qui majore les heures de la %de à la %de de chaque semaine : il en faut au moins %s avant une heure au taux légal', $hours($first->plus($beyond)), $hours($own), $terms->idcc, OvertimeBandsClause::FIRST_HOUR, $last, $hours(BigDecimal::of($needed)))];
        }
        if (!$beyond->isZero() && $first->isLessThan($legalWidth)) {
            return ['fault' => true, 'text' => \sprintf('Heures supplémentaires : %s à partir de la %de heure, alors que les heures de la %de à la %de d’une semaine ne sont pas toutes payées', $hours($beyond), self::LEGAL_FIRST_ENDS + 1, $last + 1, self::LEGAL_FIRST_ENDS)];
        }
        $most = $width * self::weeksOf($month);
        if ($own->isGreaterThan($most)) {
            return ['fault' => true, 'text' => \sprintf('Heures supplémentaires : %s au taux de la convention, plus que les %d premières heures de chaque semaine du mois (%s) : le reste est au taux légal', $hours($own), $width, $hours(BigDecimal::of($most)))];
        }

        return ['fault' => false, 'text' => \sprintf('Heures supplémentaires : %s au taux de la convention (IDCC %s), %s au taux légal', $hours($own), $terms->idcc, $hours($first->plus($beyond)))];
    }

    /**
     * control() where the convention's bands go to the end of the week (1979): the structural hours are on their rubrique, no hour
     * is at the legal rate nor counted twice, and the hours of a band come from weeks full in the bands before.
     *
     * @return array{fault: bool, text: string}
     */
    private static function ownBands(OvertimeBandsClause $clause, AgreementTerms $terms, Payslip $payslip, \DateTimeImmutable $month, BigDecimal $structural, BigDecimal $legal): array
    {
        $hours = static fn (BigDecimal $quantity): string => FrenchFormat::quantity($quantity)."\u{a0}h";
        $fault = static fn (string $text): array => ['fault' => true, 'text' => 'Heures supplémentaires : '.$text];
        $paid = BigDecimal::zero();
        $entered = [];
        foreach ($payslip->rows as $row) {
            $source = $row->explanation->source;
            if ($source?->key !== $terms->key(AgreementClauseType::OvertimeBands) || null === $row->base) {
                continue;
            }
            if (self::STRUCTURAL === $row->code) {
                $paid = $paid->plus($row->base);
            } else {
                $entered[(string) $source->path] = ($entered[(string) $source->path] ?? BigDecimal::zero())->plus($row->base);
            }
        }
        if ($paid->isLessThan($structural)) {
            return $fault(\sprintf('le contrat compte %s structurelles par mois, le bulletin en paie %s (Plan de paie › « Ajouter les rubriques de la convention »)', $hours($structural), $hours($paid)));
        }
        if (!$legal->isZero()) {
            return $fault(\sprintf('%s au taux légal, alors que la convention (IDCC %s) a le sien pour toutes les heures de la semaine', $hours($legal), $terms->idcc));
        }
        $weeks = 0;
        foreach (array_reverse($clause->own, true) as $path => ['from' => $from, 'to' => $to]) {
            $quantity = $entered[$path] ?? BigDecimal::zero();
            if (null !== $to && $to < $clause->firstEnteredHour) {
                if (!$quantity->isZero()) {
                    return $fault(\sprintf('%s de la %de à la %de heure, déjà payées chaque mois avec les heures structurelles', $hours($quantity), $from, $to));
                }
                continue;
            }
            $from = max($from, $clause->firstEnteredHour);
            if (null === $to) {
                $weeks = $quantity->isZero() ? 0 : 1;
                continue;
            }
            $width = $to - $from + 1;
            if ($quantity->isLessThan($width * $weeks)) {
                return $fault(\sprintf('%s de la %de à la %de heure, alors que des heures sont payées au-delà : il en faut au moins %s', $hours($quantity), $from, $to, $hours(BigDecimal::of($width * $weeks))));
            }
            $most = $width * self::weeksOf($month);
            if ($quantity->isGreaterThan($most)) {
                return $fault(\sprintf('%s de la %de à la %de heure, plus que n’en ont les semaines du mois (%s)', $hours($quantity), $from, $to, $hours(BigDecimal::of($most))));
            }
            $weeks = max($weeks, $quantity->dividedBy($width, 0, RoundingMode::Ceiling)->toInt());
        }
        $sum = BigDecimal::sum(BigDecimal::zero(), ...array_values($entered));

        return ['fault' => false, 'text' => \sprintf('Heures supplémentaires aux taux de la convention (IDCC %s) : %s', $terms->idcc, implode(' et ', array_filter([$structural->isZero() ? null : $hours($structural).' structurelles', $sum->isZero() ? null : $hours($sum).' du mois'])))];
    }

    /** The overtime band a rubrique pays, by the path of its rate, null for any other. */
    private static function bandOf(PayrollItemSpec $spec): ?string
    {
        $rate = $spec->employeeRate;
        if (PayrollBase::EnteredHours !== $spec->base) {
            return null;
        }

        return match (true) {
            PayrollRateSource::Agreement === $rate->getSource() && AgreementClauseType::OvertimeBands->value === $rate->getReferenceKey(),
            PayrollRateSource::HourlyRateWithPremium === $rate->getSource() && self::LEGAL_KEY === $rate->getReferenceKey() => $rate->getReferencePath(),
            default => null,
        };
    }

    /** The weeks, Monday to Sunday, that have a day in the month. */
    private static function weeksOf(\DateTimeImmutable $month): int
    {
        $first = $month->modify('first day of this month');

        return intdiv((int) $first->format('N') - 1 + (int) $first->format('t') - 1, 7) + 1;
    }
}
