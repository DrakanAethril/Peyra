<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Shared\Money;

/**
 * The end of a contract reported (lot 13, §§ 2.2, 2.3 and 5.1): the end, the seniority, the age, and the pay the
 * France Travail attestation (step 13.3) and the technical file (step 13.4) read from here and nowhere else:
 *
 * - `months`, each validated payslip of the last 25 months of the contract - 37 from the age of 55 (Unédic, notice DAJ 1250, March 2025: 53 before 1 April 2025) -, the oldest first;
 * - `missing`, the months of that window under contract without one: before the dossier, or never validated;
 * - `lastPay` and `previousPay`, the whole payslips of the last month (the settlement's) and of the one before, null
 *   when that one has none; `items`, what their rubriques stand on.
 */
final readonly class FiledContractEnd extends FiledEvent
{
    public const int MONTHS = 25;
    public const int MONTHS_FOR_SENIORS = 37;
    public const int SENIOR_AGE = 55;

    /**
     * @param array{years: int, months: int, days: int}                             $seniority
     * @param list<FiledMonthPay>                                                   $months
     * @param list<array{from: \DateTimeImmutable, to: \DateTimeImmutable}>         $missing   first days of months, each run whole
     * @param list<FiledItem>                                                       $items
     */
    public function __construct(
        FiledEmployer $employer,
        FiledPerson $person,
        public FiledEnd $end,
        public array $seniority,
        public int $age,
        public array $months,
        public array $missing,
        public FiledPay $lastPay,
        public ?FiledPay $previousPay,
        public array $items,
    ) {
        parent::__construct($employer, $person);
    }

    public function happenedOn(): \DateTimeImmutable
    {
        return $this->end->on;
    }

    public function knownOn(): \DateTimeImmutable
    {
        return $this->end->on;
    }

    /** The first day of the last month of the contract. */
    public function month(): \DateTimeImmutable
    {
        return $this->end->on->modify('first day of this month');
    }

    /** The month before, null when the contract had not begun. */
    public function previousMonth(): ?\DateTimeImmutable
    {
        $previous = $this->month()->modify('-1 month');

        return $this->person->contract->hiredOn < $this->month() ? $previous : null;
    }

    /** @return list<FiledRow> what the end of the contract paid, apart from the salaries */
    public function ruptureSums(): array
    {
        return array_merge(...array_map(static fn (FiledMonthPay $pay): array => $pay->ruptureSums(), $this->months));
    }

    public function salaries(): Money
    {
        return Money::sum(array_map(static fn (FiledMonthPay $pay): Money => $pay->salary, $this->months));
    }

    /**
     * The months the salaries are read over, the last included.
     *
     * @return list<\DateTimeImmutable> first days, the oldest first
     */
    public static function window(\DateTimeImmutable $hiredOn, \DateTimeImmutable $exitOn, int $age): array
    {
        $months = [];
        $count = $age >= self::SENIOR_AGE ? self::MONTHS_FOR_SENIORS : self::MONTHS;
        for ($month = $exitOn->modify('first day of this month'); \count($months) < $count && $month->modify('last day of this month') >= $hiredOn; $month = $month->modify('-1 month')) {
            array_unshift($months, $month);
        }

        return $months;
    }

    /**
     * @param list<\DateTimeImmutable> $months those without a payslip, in order
     *
     * @return list<array{from: \DateTimeImmutable, to: \DateTimeImmutable}>
     */
    public static function runs(array $months): array
    {
        $runs = [];
        foreach ($months as $month) {
            $last = array_key_last($runs);
            if (null !== $last && $runs[$last]['to']->modify('+1 month') == $month) {
                $runs[$last]['to'] = $month;
            } else {
                $runs[] = ['from' => $month, 'to' => $month];
            }
        }

        return $runs;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            ...$this->head(),
            'end' => $this->end->toArray(),
            'seniority' => $this->seniority,
            'age' => $this->age,
            'months' => array_map(static fn (FiledMonthPay $pay): array => $pay->toArray(), $this->months),
            'missing' => array_map(static fn (array $run): array => ['from' => $run['from']->format('Y-m-d'), 'to' => $run['to']->format('Y-m-d')], $this->missing),
            'lastPay' => $this->lastPay->toArray(),
            'previousPay' => $this->previousPay?->toArray(),
            'items' => array_map(static fn (FiledItem $item): array => $item->toArray(), $this->items),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $read = new SnapshotReader($data);
        $seniority = $read->map('seniority');

        return new self(
            FiledEmployer::read($read->map('employer')),
            FiledPerson::readPerson(self::part($data, 'person')),
            FiledEnd::read($read->map('end')),
            ['years' => $seniority->int('years'), 'months' => $seniority->int('months'), 'days' => $seniority->int('days')],
            $read->int('age'),
            array_values(array_map(static fn (mixed $pay): FiledMonthPay => FiledMonthPay::fromArray(\is_array($pay) ? $pay : []), self::part($data, 'months'))),
            array_map(static fn (SnapshotReader $run): array => ['from' => FiledDates::of($run, 'from'), 'to' => FiledDates::of($run, 'to')], $read->maps('missing')),
            FiledPay::fromArray(self::part($data, 'lastPay')),
            null === ($data['previousPay'] ?? null) ? null : FiledPay::fromArray(self::part($data, 'previousPay')),
            array_map(FiledItem::read(...), $read->maps('items')),
        );
    }
}
