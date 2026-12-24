<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `apprentice_pay`: the least pay of an apprentice by year of contract, by age.
 *
 * - `percent_of_minimum` (1486, accord of 28 June 2011): a percentage of the SMIC under 21, of the higher of the SMIC and the
 *   level's minimum from 21. From 18 the text separates the engineers' diplomas (level I) from the others (II and III); the
 *   category of the job aimed at stands for it.
 * - `percent_of_grid_by_year` (1979, avenant n° 35, art. 2): at every age a percentage of the higher of the SMIC and the
 *   minimum of a level the year of contract gives (`$levels`), whatever the job aimed at; from 26, its own shares.
 */
final readonly class ApprenticePayClause
{
    public const string GRID_BY_YEAR = 'percent_of_grid_by_year';
    private const string EVERY_CATEGORY = '';

    /**
     * @param list<BigDecimal>                $under18 the three years' percentages
     * @param array<string, list<BigDecimal>> $from18  by category (one entry for all of them with `percent_of_grid_by_year`)
     * @param array<string, list<BigDecimal>> $from21  likewise
     * @param array<string, list<BigDecimal>> $from26  likewise; empty: those from 21 hold
     * @param list<string>                    $levels  the level of each year of contract; empty for `percent_of_minimum`
     */
    public function __construct(public array $under18, public array $from18, public array $from21, public array $from26 = [], public array $levels = [])
    {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $years = static fn (mixed $node): array => array_map(ClauseValue::decimal(...), ClauseValue::list($node));
        if (isset($fields['levels'])) {
            $all = static fn (mixed $node): array => [self::EVERY_CATEGORY => $years($node)];

            return new self($years($fields['under_18']), $all($fields['from_18']), $all($fields['from_21']), $all($fields['from_26']), ClauseValue::texts($fields['levels']));
        }

        return new self($years($fields['under_18']), array_map($years, ClauseValue::map($fields['from_18'])), array_map($years, ClauseValue::map($fields['from_21'])));
    }

    /** The level whose minimum the share is of that year of contract (1 to 3); null: the job aimed at's own. */
    public function levelOf(int $year): ?string
    {
        return $this->levels[$year - 1] ?? null;
    }

    /** @param int $year 1 to 3 */
    public function percentFor(int $age, int $year, string $category): ?BigDecimal
    {
        $category = [] === $this->levels ? $category : self::EVERY_CATEGORY;
        $years = match (true) {
            $age < 18 => $this->under18,
            $age < 21 => $this->from18[$category] ?? [],
            $age < 26 || [] === $this->from26 => $this->from21[$category] ?? [],
            default => $this->from26[$category] ?? [],
        };

        return $years[$year - 1] ?? null;
    }
}
