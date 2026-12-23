<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\SocialFilingNature;

/**
 * The events a dossier reported on the simulated social portal (lot 13, § 2.2), pure, read from its filings: which are in
 * force - accepted, and not replaced by another accepted one -, the return of each leave, the end of each contract. A
 * rejected filing counts for nothing. Employees by their matricule.
 */
final class SocialEvents
{
    /** @var array<string, FiledEvent> */
    private array $contents = [];

    /** @param list<SocialFiling> $filings the events', oldest first */
    public function __construct(public readonly array $filings)
    {
    }

    public function content(SocialFiling $filing): FiledEvent
    {
        return $this->contents[$filing->getNumber()] ??= $filing->getEvent();
    }

    public function find(string $number): ?SocialFiling
    {
        foreach ($this->filings as $filing) {
            if ($filing->getNumber() === $number) {
                return $filing;
            }
        }

        return null;
    }

    /** The accepted filing that took the place of that one, null while it is in force or when it was rejected. */
    public function replacementOf(SocialFiling $filing): ?SocialFiling
    {
        foreach ($this->filings as $other) {
            if ($other->isAccepted() && $other->getReplacesNumber() === $filing->getNumber()) {
                return $other;
            }
        }

        return null;
    }

    public function isInForce(SocialFiling $filing): bool
    {
        return $filing->isAccepted() && null === $this->replacementOf($filing);
    }

    /** The last filing of that nature about that employee, whatever became of it. */
    public function lastOf(SocialFilingNature $nature, string $employee): ?SocialFiling
    {
        return array_find(array_reverse($this->filings), static fn (SocialFiling $filing): bool => $filing->getNature() === $nature && $filing->getEmployeeNumber() === $employee);
    }

    /** The end of that employee's contract in force. */
    public function endOf(string $employee): ?SocialFiling
    {
        return array_find($this->filings, fn (SocialFiling $filing): bool => SocialFilingNature::ContractEnd === $filing->getNature() && $filing->getEmployeeNumber() === $employee && $this->isInForce($filing));
    }

    /** The same, as the DSN of its month repeats it. */
    public function reportedEnd(string $employee): ?ReportedEnd
    {
        $filing = $this->endOf($employee);
        $content = null === $filing ? null : $this->content($filing);

        return null !== $filing && $content instanceof FiledContractEnd ? new ReportedEnd($employee, $content->person->name(), $filing->getNumber(), $content->end) : null;
    }

    /** The return in force from that leave, whichever of the leave's successive filings it named. */
    public function returnFrom(SocialFiling $leave): ?SocialFiling
    {
        foreach ($this->filings as $filing) {
            if (SocialFilingNature::EarlyReturn !== $filing->getNature() || !$this->isInForce($filing)) {
                continue;
            }
            $content = $this->content($filing);
            if ($content instanceof FiledReturn && $this->latest($content->leaveNumber)?->getNumber() === $leave->getNumber()) {
                return $filing;
            }
        }

        return null;
    }

    /** @return list<ReportedLeave> the leaves in force, with their returns, in the order they were reported */
    public function leaves(): array
    {
        $leaves = [];
        foreach ($this->filings as $filing) {
            if (SocialFilingNature::SickLeave !== $filing->getNature() || !$this->isInForce($filing)) {
                continue;
            }
            $content = $this->content($filing);
            $return = $this->returnFrom($filing);
            if ($content instanceof FiledSickLeave) {
                $leaves[] = new ReportedLeave($content->person->number, $content->person->name(), $filing->getNumber(), $content->leave, $return?->getNumber(), null === $return ? null : $this->content($return)->happenedOn());
            }
        }

        return $leaves;
    }

    /** @return list<ReportedLeave> those of a period, both days included, of one employee when named */
    public function leavesTouching(\DateTimeImmutable $from, \DateTimeImmutable $to, ?string $employee = null): array
    {
        return array_values(array_filter($this->leaves(), static fn (ReportedLeave $leave): bool => $leave->touches($from, $to) && (null === $employee || $leave->employee === $employee)));
    }

    /** What stands today in the place of that filing: itself, or the last one that replaced it. */
    private function latest(string $number): ?SocialFiling
    {
        $filing = $this->find($number);
        while (null !== $filing && null !== ($next = $this->replacementOf($filing))) {
            $filing = $next;
        }

        return $filing;
    }
}
