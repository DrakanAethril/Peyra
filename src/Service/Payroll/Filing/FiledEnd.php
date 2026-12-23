<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\ContractBreaker;
use App\Enum\Payroll\ContractEndCode;
use App\Service\Payroll\Payslip\SnapshotReader;

/**
 * The end of a contract as it was reported (lot 13, § 2.2), frozen: its last day, its reason as the DSN codes it, who
 * broke it, the last day worked and paid at the usual salary, the interview of a dismissal, the notice. The day it was
 * notified is on the exit (FiledExit).
 */
final readonly class FiledEnd
{
    /** @param list<FiledNotice> $notice */
    public function __construct(
        public \DateTimeImmutable $on,
        public ContractEndCode $code,
        public ?ContractBreaker $endedBy,
        public \DateTimeImmutable $lastWorkedOn,
        public ?\DateTimeImmutable $interviewOn,
        public array $notice,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'on' => $this->on->format('Y-m-d'),
            'code' => $this->code->value,
            'endedBy' => $this->endedBy?->value,
            'lastWorkedOn' => $this->lastWorkedOn->format('Y-m-d'),
            'interviewOn' => $this->interviewOn?->format('Y-m-d'),
            'notice' => array_map(static fn (FiledNotice $period): array => $period->toArray(), $this->notice),
        ];
    }

    public static function read(SnapshotReader $read): self
    {
        $endedBy = $read->nullableString('endedBy');

        return new self(FiledDates::of($read, 'on'), ContractEndCode::from($read->string('code')), null === $endedBy ? null : ContractBreaker::from($endedBy), FiledDates::of($read, 'lastWorkedOn'), FiledDates::nullable($read, 'interviewOn'), array_map(FiledNotice::read(...), $read->maps('notice')));
    }
}
