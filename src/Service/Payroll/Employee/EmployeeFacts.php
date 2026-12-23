<?php

declare(strict_types=1);

namespace App\Service\Payroll\Employee;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\PayrollBase;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Payroll\Payslip\PayslipSnapshot;

/**
 * What the compared correction reads of a dossier's employees (lot 9, step 9A.12; conception § 16.4): per employee, the
 * level and the modality of the working time (step 9C.1; absent from an answer key recorded before) of their latest
 * terms, the trial period their contract writes, their exit - the day it was notified and the contract's last day,
 * which is the notice's end - and the indemnity of rupture their last payslip pays, once
 * validated (its rubriques recognised by their base, never their code). Read alike in a mission's answer-key copy -
 * which the answer key records - and in a student's copy, inside the dossier's context. `outside()` is pure: what the
 * copy held when it was made is left out, field by field, as the answer key's entries leave out its baseline.
 *
 * @phpstan-type ExitFact array{reason: string, notifiedOn: ?string, exitOn: string}
 * @phpstan-type EmployeeFact array{number: string, name: string, level: ?string, modality?: ?string, trialPeriod: ?string, exit: ?ExitFact, indemnity: ?int}
 */
final readonly class EmployeeFacts
{
    public function __construct(
        private EmployeeRepository $employees,
        private MonthlyPayslipRepository $payslips,
        private PayrollItemRepository $items,
    ) {
    }

    /** @return list<EmployeeFact> by matricule, inside the dossier's context */
    public function of(Dossier $dossier): array
    {
        $bases = [];
        foreach ($this->items->findPlan($dossier) as $item) {
            $bases[$item->getCode()] = $item->getBase();
        }
        $facts = [];
        foreach ($this->employees->findByDossier($dossier) as $employee) {
            $terms = $employee->getTerms();
            $latest = [] === $terms ? null : $terms[\count($terms) - 1];
            $exitOn = $employee->getExitOn();
            $reason = $employee->getExitReason();
            $facts[] = [
                'number' => $employee->getRegistrationNumber(),
                'name' => $employee->getFullName(),
                'level' => $latest?->getAgreementLevel(),
                'modality' => $latest?->getWorkingTimeModality(),
                'trialPeriod' => $employee->getTrialPeriod(),
                'exit' => null === $exitOn || null === $reason ? null : ['reason' => $reason->value, 'notifiedOn' => $employee->getExitNotifiedOn()?->format('Y-m-d'), 'exitOn' => $exitOn->format('Y-m-d')],
                'indemnity' => null === $exitOn ? null : $this->indemnity($employee, $exitOn, $bases),
            ];
        }

        return $facts;
    }

    /**
     * The facts the copy changed since its baseline: per employee, each field that differs from the baseline's (an
     * employee absent from it brings every field it holds); a field it did not change is null, an employee left with
     * none is dropped.
     *
     * @param list<EmployeeFact> $facts
     * @param list<EmployeeFact> $baseline
     *
     * @return list<EmployeeFact>
     */
    public static function outside(array $facts, array $baseline): array
    {
        $before = [];
        foreach ($baseline as $fact) {
            $before[$fact['number']] = $fact;
        }
        $kept = [];
        foreach ($facts as $fact) {
            $old = $before[$fact['number']] ?? null;
            $changed = $fact;
            foreach (['level', 'modality', 'trialPeriod', 'exit', 'indemnity'] as $field) {
                if (null !== $old && ($old[$field] ?? null) === ($fact[$field] ?? null)) {
                    $changed[$field] = null;
                }
            }
            if (null !== $changed['level'] || null !== ($changed['modality'] ?? null) || null !== $changed['trialPeriod'] || null !== $changed['exit'] || null !== $changed['indemnity']) {
                $kept[] = $changed;
            }
        }

        return $kept;
    }

    /**
     * The indemnity of rupture paid by the payslip of the exit's month, once validated: its rubriques whose base pays
     * an indemnity (the part in the gross pay, the part exempt); null without that payslip validated or without one.
     *
     * @param array<string, PayrollBase> $bases by rubrique code
     */
    private function indemnity(Employee $employee, \DateTimeImmutable $exitOn, array $bases): ?int
    {
        $payslip = $this->payslips->findOne($employee, $exitOn->modify('first day of this month'));
        $frozen = true === $payslip?->isValidated() ? $payslip->getFrozen() : null;
        if (null === $frozen) {
            return null;
        }
        $cents = null;
        foreach (PayslipSnapshot::fromArray($frozen)->rows as $row) {
            $base = $bases[$row->code] ?? null;
            if (null !== $base && ($base->isSeveranceGross() || $base->isSeveranceExempt())) {
                $cents = ($cents ?? 0) + $row->employeeAmount->cents;
            }
        }

        return $cents;
    }
}
