<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * `overtime_bands`: the collective weekly hours and the premium of overtime. `bands: legal` (3222) is the Code du
 * travail's, with a floor when the convention sets one. A list of bands (787, art. 8.2.3.2, step 9B.5b) gives the
 * convention's own premium to the hours of a week from the 36th on, one band after the other; the Code du travail's
 * applies beyond the last. `payment: written_agreement` says those hours are a replacement rest unless the employee
 * agreed in writing to be paid. A collective time above the legal one (1979: 39 hours a week, 169 a month) has hours that are
 * overtime every week, « structurelles »: a contract's monthly hours then hold them (structuralHoursOf()). The yearly quota and
 * the replacement rest are information. A band is named « from_36 », after its first hour: the path of the rubrique that pays it.
 */
final readonly class OvertimeBandsClause
{
    public const string LEGAL = 'legal';
    public const string CONVENTIONAL = 'conventional';
    /** The first hour of overtime of a week: the 36th (Code du travail, L3121-27 and L3121-28). */
    public const int FIRST_HOUR = 36;

    /**
     * @param BigDecimal|null                                           $minimumRate a fraction: 0.25 for 25 %
     * @param array<string, array{from: int, to: ?int, rate: BigDecimal}> $own        the convention's bands by path, in order; rates as fractions
     * @param BigDecimal|null $monthlyHours    the month's hours of the collective time (169), null when it is the legal one
     * @param BigDecimal|null $structuralHours those of them that are overtime (17.33), with `$monthlyHours`
     * @param list<BigDecimal> $replacementRest the rest that may replace an hour of each band, a fraction (1.10)
     */
    public function __construct(
        public BigDecimal $collectiveWeeklyHours,
        public string $bands,
        public ?BigDecimal $minimumRate,
        public array $own = [],
        public bool $paidOnWrittenAgreement = false,
        public ?BigDecimal $monthlyHours = null,
        public ?BigDecimal $structuralHours = null,
        public ?int $annualQuotaHours = null,
        public array $replacementRest = [],
        /** The first hour of a week a contract does not hold already: the 36th, the 40th with structural hours (beyond()). */
        public int $firstEnteredHour = self::FIRST_HOUR,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $own = [];
        if (\is_array($fields['bands'])) {
            foreach (ClauseValue::list($fields['bands']) as $node) {
                $band = ClauseValue::map($node);
                $from = ClauseValue::integer($band['from_hour']);
                $own['from_'.$from] = ['from' => $from, 'to' => null === $band['to_hour'] ? null : ClauseValue::integer($band['to_hour']), 'rate' => ClauseValue::rate($band['rate'])];
            }
        }

        return new self(
            ClauseValue::decimal($fields['collective_weekly_hours']),
            [] === $own ? ClauseValue::text($fields['bands']) : self::CONVENTIONAL,
            isset($fields['minimum_rate']) ? ClauseValue::rate($fields['minimum_rate']) : null,
            $own,
            isset($fields['payment']),
            isset($fields['monthly_hours']) ? ClauseValue::decimal($fields['monthly_hours']) : null,
            isset($fields['structural_overtime_hours']) ? ClauseValue::decimal($fields['structural_overtime_hours']) : null,
            isset($fields['annual_quota_hours']) ? ClauseValue::integer($fields['annual_quota_hours']) : null,
            isset($fields['replacement_rest']) ? array_map(ClauseValue::rate(...), ClauseValue::list($fields['replacement_rest'])) : [],
        );
    }

    /** The month's hours at the legal time, those the base salary pays (169 − 17.33 = 151.67); null without structural hours. */
    public function legalMonthlyHours(): ?BigDecimal
    {
        return null === $this->monthlyHours || null === $this->structuralHours ? null : $this->monthlyHours->minus($this->structuralHours);
    }

    /**
     * The monthly hours of a full time at the legal duration in an establishment whose collective time is longer (step 9D.2): part
     * time starts below the legal duration, not below the collective one (L3123-1). Null where the two are one.
     */
    public function legalFullTime(?string $collectiveHours): ?string
    {
        $legal = $this->legalMonthlyHours();

        return null === $legal || null === $collectiveHours || $legal->isGreaterThanOrEqualTo($collectiveHours) ? null : (string) $legal;
    }

    /**
     * The structural overtime inside the monthly hours of a contract: what goes beyond the legal month (17.33 of 169; none for
     * 151.67 or a part-time contract). The contract's base salary pays the others.
     */
    public function structuralHoursOf(BigDecimal $contractHours): BigDecimal
    {
        $legal = $this->legalMonthlyHours();

        return null === $legal || $contractHours->isLessThanOrEqualTo($legal) ? BigDecimal::zero() : $contractHours->minus($legal);
    }

    /**
     * The clause for a contract of these monthly hours (step 9D.2): its structural hours are paid every month, so the overtime
     * entered on the payslip starts after them, at the 40th hour of a week for a contract of 169 hours (12/52 of it a week).
     */
    public function beyond(BigDecimal $contractHours): self
    {
        return $this->structuralHoursOf($contractHours)->isZero() ? $this : clone($this, ['firstEnteredHour' => $contractHours->multipliedBy(12)->dividedBy(52, 0, RoundingMode::HalfUp)->toInt() + 1]);
    }

    /** The convention's premium of the band a path names, a fraction; null when it has none there. */
    public function rateOf(?string $path): ?BigDecimal
    {
        return $this->own[$path ?? '']['rate'] ?? null;
    }

    /** The last hour of the week the convention's own bands cover; null when they never end. */
    public function lastHour(): ?int
    {
        $last = array_key_last($this->own);

        return null === $last ? self::FIRST_HOUR - 1 : $this->own[$last]['to'];
    }
}
