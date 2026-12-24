<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Shared\FrenchFormat;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * One modality of `working_time_forfaits`: in hours a week - with, or not, the variations the salary includes and a
 * limit of days - or, without weekly hours, a number of days a year (a « forfait jours »); what it raises the
 * conventional minimum to, in percent, a level possibly having its own; and who may have it: categories, a level of
 * the grid and those after it - or a salary above `orSalaryAbove` instead -, a least salary.
 */
final readonly class WorkingTimeModality
{
    public const string MONTHLY_CEILING = 'monthly_ceiling';
    public const string TWICE_ANNUAL_CEILING = 'twice_annual_ceiling';
    /** How the mention of a forfait in days starts, frozen with the payslips and the filings: never reworded. */
    private const string IN_DAYS = 'Forfait annuel en jours';

    /**
     * @param BigDecimal|null           $minimumPercent 115 for 115 %, null: the minimum as it is
     * @param array<string, BigDecimal> $percentByLevel by level code
     * @param list<string>              $categories
     */
    public function __construct(
        public string $code,
        public string $label,
        public ?BigDecimal $weeklyHours,
        public ?BigDecimal $includedVariationPercent,
        public ?int $maxDays,
        public ?BigDecimal $minimumPercent,
        public array $percentByLevel,
        public array $categories,
        public ?string $minSalary,
        public ?string $minLevel,
        public ?string $orSalaryAbove,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $eligibility = ClauseValue::map($fields['eligibility']);
        $text = static fn (string $field): ?string => isset($eligibility[$field]) ? ClauseValue::text($eligibility[$field]) : null;

        return new self(
            ClauseValue::text($fields['code']),
            ClauseValue::text($fields['label']),
            isset($fields['weekly_hours']) ? ClauseValue::decimal($fields['weekly_hours']) : null,
            isset($fields['included_variation_percent']) ? ClauseValue::decimal($fields['included_variation_percent']) : null,
            isset($fields['max_days']) ? ClauseValue::integer($fields['max_days']) : null,
            isset($fields['minimum_percent']) ? ClauseValue::decimal($fields['minimum_percent']) : null,
            array_map(ClauseValue::decimal(...), ClauseValue::map($fields['minimum_percent_by_level'] ?? [])),
            ClauseValue::texts($eligibility['categories']),
            $text('min_salary'),
            $text('min_level'),
            $text('or_salary_above'),
        );
    }

    /** A forfait counted in days: its hours are not, so it has no overtime. */
    public function isInDays(): bool
    {
        return null === $this->weeklyHours;
    }

    /** The mention of a forfait of so many days a year. */
    public static function daysMention(int $days): string
    {
        return \sprintf('%s : %d jours par an', self::IN_DAYS, $days);
    }

    /** Whether a mention, a frozen payslip's for one, is that of a forfait in days. */
    public static function saysDays(?string $mention): bool
    {
        return str_starts_with((string) $mention, self::IN_DAYS);
    }

    /**
     * The nature and volume of the forfait, a mention of the payslip (R3243-1 of the code du travail): days a year for a
     * forfait in days, hours a week for one in hours whose salary includes variations; null for the plain week, which is
     * no forfait.
     */
    public function forfaitMention(): ?string
    {
        if ($this->isInDays()) {
            return null === $this->maxDays ? null : self::daysMention($this->maxDays);
        }
        if (null === $this->includedVariationPercent || null === $this->weeklyHours) {
            return null;
        }
        $minutes = $this->weeklyHours->multipliedBy(BigDecimal::of(100)->plus($this->includedVariationPercent))->multipliedBy(60)
            ->dividedBy(100, 0, RoundingMode::HalfUp)->toInt();
        $duration = FrenchFormat::duration($minutes);

        // Kept to one printed line: a second one pushes a full payslip onto a second page.
        return null === $this->maxDays
            ? \sprintf('Forfait heures : %s par semaine au plus', $duration)
            : \sprintf('Forfait heures : %s par semaine, %d jours par an au plus', $duration, $this->maxDays);
    }

    /** What the minimum of that level is raised to, in percent; null: not raised. */
    public function percentFor(string $level): ?BigDecimal
    {
        return $this->percentByLevel[$level] ?? $this->minimumPercent;
    }
}
