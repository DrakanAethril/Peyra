<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Payslip\SnapshotReader;

/** The exit of an employee as a filing declared it (lot 13, § 5.1), frozen: the fiche's, when it falls in the month. */
final readonly class FiledExit
{
    public function __construct(
        public \DateTimeImmutable $on,
        public ?ExitReason $reason,
        public ?ExitGround $ground,
        public ?\DateTimeImmutable $notifiedOn,
        public ?\DateTimeImmutable $noticeWaivedFrom,
        public bool $pensionEntitled,
    ) {
    }

    /** The exit recorded between two days, included; null when there is none. */
    public static function between(Employee $employee, \DateTimeImmutable $from, \DateTimeImmutable $to): ?self
    {
        $on = $employee->getExitOn();

        return null === $on || $on < $from || $on > $to ? null : new self($on, $employee->getExitReason(), $employee->getExitGround(), $employee->getExitNotifiedOn(), $employee->getExitNoticeWaivedFrom(), $employee->isExitPensionEntitled());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'on' => $this->on->format('Y-m-d'),
            'reason' => $this->reason?->value,
            'ground' => $this->ground?->value,
            'notifiedOn' => $this->notifiedOn?->format('Y-m-d'),
            'noticeWaivedFrom' => $this->noticeWaivedFrom?->format('Y-m-d'),
            'pensionEntitled' => $this->pensionEntitled,
        ];
    }

    public static function read(SnapshotReader $read): self
    {
        $reason = $read->nullableString('reason');
        $ground = $read->nullableString('ground');

        return new self(FiledDates::of($read, 'on'), null === $reason ? null : ExitReason::from($reason), null === $ground ? null : ExitGround::from($ground), FiledDates::nullable($read, 'notifiedOn'), FiledDates::nullable($read, 'noticeWaivedFrom'), $read->bool('pensionEntitled'));
    }
}
