<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Shared\Money;

/**
 * All the DSN of a month says (lot 13, § 5.1), pure: the employer, each employee with the contract and the payslip
 * validated, what is declared to each body, what leaves at the due date, what the rubriques met mean, and the events reported it repeats. Read today by
 * MonthlyFilingReader, frozen on the SocialFiling at the deposit, read back from it: the acknowledgement and the
 * technical file (step 13.4) take nothing from anywhere else. Matricules, numbers and ranks, never a database id.
 */
final readonly class MonthlyFilingContent
{
    /**
     * @param list<FiledIndividual> $individuals
     * @param list<FiledBody>       $bodies
     * @param list<FiledPayment>    $payments
     * @param list<FiledItem>       $items
     * @param list<ReportedLeave>   $leaves the sick leaves reported that touch the month, with their returns (step 13.2)
     * @param list<ReportedEnd>     $ends   the ends of contract reported for the exits of the month
     */
    public function __construct(
        public \DateTimeImmutable $month,
        public \DateTimeImmutable $payDay,
        public FiledEmployer $employer,
        public array $individuals,
        public array $bodies,
        public array $payments,
        public array $items,
        public array $leaves = [],
        public array $ends = [],
    ) {
    }

    /** The contributions declared, both shares, every body. */
    public function contributions(): Money
    {
        return Money::sum(array_map(static fn (FiledBody $body): Money => $body->total(), $this->bodies));
    }

    /** What leaves at the due date: the bodies, then the withholding tax. */
    public function due(): Money
    {
        return Money::sum(array_map(static fn (FiledPayment $payment): Money => $payment->amount, $this->payments));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'month' => $this->month->format('Y-m-d'),
            'payDay' => $this->payDay->format('Y-m-d'),
            'employer' => $this->employer->toArray(),
            'individuals' => array_map(static fn (FiledIndividual $individual): array => $individual->toArray(), $this->individuals),
            'bodies' => array_map(static fn (FiledBody $body): array => $body->toArray(), $this->bodies),
            'payments' => array_map(static fn (FiledPayment $payment): array => $payment->toArray(), $this->payments),
            'items' => array_map(static fn (FiledItem $item): array => $item->toArray(), $this->items),
            'leaves' => array_map(static fn (ReportedLeave $leave): array => $leave->toArray(), $this->leaves),
            'ends' => array_map(static fn (ReportedEnd $end): array => $end->toArray(), $this->ends),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $read = new SnapshotReader($data);

        return new self(
            FiledDates::of($read, 'month'),
            FiledDates::of($read, 'payDay'),
            FiledEmployer::read($read->map('employer')),
            array_values(array_map(static fn (mixed $individual): FiledIndividual => FiledIndividual::fromArray(\is_array($individual) ? $individual : []), \is_array($data['individuals'] ?? null) ? $data['individuals'] : [])),
            array_map(FiledBody::read(...), $read->maps('bodies')),
            array_map(FiledPayment::read(...), $read->maps('payments')),
            array_map(FiledItem::read(...), $read->maps('items')),
            array_map(ReportedLeave::read(...), $read->maps('leaves')),
            array_map(ReportedEnd::read(...), $read->maps('ends')),
        );
    }
}
