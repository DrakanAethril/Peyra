<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

/**
 * The sick leave a payslip carries (step 9A.9a, « Absences » card): the arrest's first and last day, as the
 * certificate says - the whole arrest, not its days in the month. Two months' payslips of one arrest carry the same
 * first day; « Proposer le maintien » replays it from there (SickPayProposals).
 */
final readonly class SickLeave
{
    public function __construct(public \DateTimeImmutable $from, public \DateTimeImmutable $to)
    {
        if ($to < $from) {
            throw new \InvalidArgumentException('An arrest ends on or after its first day.');
        }
    }

    /** @return array{from: string, to: string} */
    public function toArray(): array
    {
        return ['from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')];
    }

    public static function fromArray(mixed $stored): ?self
    {
        if (!\is_array($stored) || !\is_string($stored['from'] ?? null) || !\is_string($stored['to'] ?? null)) {
            return null;
        }
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $stored['from']);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $stored['to']);

        return false === $from || false === $to || $to < $from ? null : new self($from, $to);
    }
}
