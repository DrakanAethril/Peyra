<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ExitNoticeKind;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Payslip\SnapshotReader;

/** A period of the notice of an end of contract (lot 13, § 5.1), frozen: how it was done and paid, and from which day to which; no days without a notice. */
final readonly class FiledNotice
{
    public function __construct(public ExitNoticeKind $kind, public ?\DateTimeImmutable $from = null, public ?\DateTimeImmutable $to = null)
    {
    }

    /**
     * The notice of the exit recorded, in periods that follow each other: worked from its notification, then waived and
     * paid from the day the fiche gives. No notice for a term, a misconduct, a conventional or an early termination,
     * nor when the contract ends on the day of the notification.
     *
     * @return non-empty-list<self>
     */
    public static function of(Employee $employee): array
    {
        $reason = $employee->getExitReason();
        $from = $employee->getExitNotifiedOn();
        $to = $employee->getExitOn();
        if (null === $reason || null === $from || null === $to || $from >= $to || true === $employee->getExitGround()?->isMisconduct()) {
            return [new self(ExitNoticeKind::None)];
        }
        if (ExitReason::TrialPeriod === $reason) {
            return [new self(ExitNoticeKind::TrialDelay, $from, $to)];
        }
        if (!$reason->mayWaiveNotice()) {
            return [new self(ExitNoticeKind::None)];
        }
        $waivedFrom = $employee->getExitNoticeWaivedFrom();
        if (null === $waivedFrom) {
            return [new self(ExitNoticeKind::Worked, $from, $to)];
        }
        $waived = new self(ExitNoticeKind::Waived, $waivedFrom, $to);

        return $waivedFrom <= $from ? [$waived] : [new self(ExitNoticeKind::Worked, $from, $waivedFrom->modify('-1 day')), $waived];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'from' => $this->from?->format('Y-m-d'), 'to' => $this->to?->format('Y-m-d')];
    }

    public static function read(SnapshotReader $read): self
    {
        return new self(ExitNoticeKind::from($read->string('kind')), FiledDates::nullable($read, 'from'), FiledDates::nullable($read, 'to'));
    }
}
