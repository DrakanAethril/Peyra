<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Payroll\Declaration\DsnPreparation;
use App\Service\Payroll\Declaration\DsnStatements;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Statement\PayrollAllocation;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Regulatory\MissingRegulatoryValue;

/**
 * Reads what the DSN of a month would declare today (lot 13, § 2.1): the preparatory state (DsnStatements) - the
 * validated payslips, the bodies, the payments -, what it leaves on the fiches and in the plan, and the events in
 * force on the portal the month repeats (step 13.2). It calculates nothing. Read inside the dossier's context.
 */
final readonly class MonthlyFilingReader
{
    public function __construct(private DsnStatements $statements, private MonthlyPayslipRepository $payslips, private PayrollStatementsReader $reader, private SocialFilingRepository $filings)
    {
    }

    /** @throws MissingRegulatoryValue */
    public function of(Dossier $dossier, \DateTimeImmutable $month): MonthlyFilingContent
    {
        return $this->from($dossier, $this->statements->of($dossier, $month));
    }

    /** The same, on a preparatory state read already. */
    public function from(Dossier $dossier, DsnPreparation $preparation): MonthlyFilingContent
    {
        $month = $preparation->statements->month;
        $payDay = $month->modify('last day of this month');
        $payslips = [];
        foreach ($this->payslips->findValidatedOfMonth($dossier, $month) as $payslip) {
            $payslips[$payslip->getEmployee()->getRegistrationNumber()] = $payslip;
        }
        $individuals = [];
        foreach ($preparation->individuals as $individual) {
            $payslip = $payslips[$individual->number] ?? throw new \LogicException('A preparatory state reads the validated payslips.');
            $employee = $payslip->getEmployee();
            $conventional = ['agreementCode' => $individual->agreementCode, 'conventionalStatus' => $individual->conventionalStatus, 'positioning' => $individual->positioning];
            $contract = FiledContract::of($employee, $employee->termsAt($payDay), $conventional, PayslipSnapshot::forfaitOf($payslip->getFrozen() ?? []));
            $individuals[] = new FiledIndividual(FiledPerson::person($employee, $contract, FiledExit::between($employee, $month, $payDay)), FiledPay::of($payslip));
        }

        $bodies = [];
        $ranks = [];
        foreach ($preparation->bodies() as $state) {
            $ranks[$state['key']] = \count($bodies);
            $body = $state['body'];
            $bodies[] = new FiledBody($body?->getKind(), $body?->getName() ?? 'Cotisations sans organisme', $body?->getReference() ?? '', $state['employee'], $state['employer']);
        }
        $payments = [];
        foreach ($preparation->payments as $due) {
            $payments[] = new FiledPayment($due->label, $due->amount, str_starts_with($due->key, 'body-') ? $ranks[substr($due->key, 5)] ?? null : null);
        }

        $chart = $this->reader->chart($dossier);
        $items = [];
        foreach ($preparation->individuals as $individual) {
            foreach ($individual->payslip->rows as $row) {
                $spec = $chart->item($row->code);
                if (null !== $spec) {
                    $items[$row->code] = FiledItem::of($spec, null === $spec->body ? null : $ranks[PayrollAllocation::bodyKey($spec->body)] ?? null);
                }
            }
        }
        ksort($items, \SORT_STRING);

        $events = new SocialEvents($this->filings->findEvents($dossier));
        [$leaves, $ends] = [[], []];
        foreach ($individuals as $individual) {
            $leaves = [...$leaves, ...$events->leavesTouching($month, $payDay, $individual->number)];
            $end = null === $individual->exit ? null : $events->reportedEnd($individual->number);
            if (null !== $end && $end->end->on == $individual->exit->on) {
                $ends[] = $end;
            }
        }

        return new MonthlyFilingContent($month, $payDay, FiledEmployer::of($dossier->getCompany(), $this->statements->establishment($dossier), $preparation->agreementCode, $this->statements->legalHours($dossier, $payDay)), $individuals, $bodies, $payments, array_values($items), $leaves, $ends);
    }
}
