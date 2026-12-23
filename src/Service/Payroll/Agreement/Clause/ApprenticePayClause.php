<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `apprentice_pay` (1486, accord of 28 June 2011): the least pay of an apprentice by year of contract - a percentage of the
 * SMIC under 21, of the higher of the SMIC and the level's minimum from 21. From 18 the text separates the engineers'
 * diplomas (level I) from the others (II and III); the category of the job aimed at stands for it.
 */
final readonly class ApprenticePayClause
{
    /**
     * @param list<BigDecimal>                $under18 the three years' percentages
     * @param array<string, list<BigDecimal>> $from18  by category
     * @param array<string, list<BigDecimal>> $from21  by category
     */
    public function __construct(public array $under18, public array $from18, public array $from21)
    {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $years = static fn (mixed $node): array => array_map(ClauseValue::decimal(...), ClauseValue::list($node));

        return new self($years($fields['under_18']), array_map($years, ClauseValue::map($fields['from_18'])), array_map($years, ClauseValue::map($fields['from_21'])));
    }

    /** @param int $year 1 to 3 */
    public function percentFor(int $age, int $year, string $category): ?BigDecimal
    {
        $years = match (true) {
            $age < 18 => $this->under18,
            $age < 21 => $this->from18[$category] ?? [],
            default => $this->from21[$category] ?? [],
        };

        return $years[$year - 1] ?? null;
    }
}
