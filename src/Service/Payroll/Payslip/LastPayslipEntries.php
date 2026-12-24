<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\PayrollBase;
use App\Service\Payroll\Plan\PayrollItemSpec;

/**
 * What the « Éléments du mois » card asks more on the last payslip of a contract (step 4.4c), pure:
 * when the exit's last day falls in the month paid and the plan has the rubrique that pays it - the
 * paid leave acquired and not taken (base « indemnité compensatrice »), the contract's gross pay of the
 * months before for the end of a fixed-term contract at its term (base « brut du CDD »), the reference
 * salary of a dismissal's or a conventional termination's indemnity, and for the latter the amount
 * agreed. Step 4.8a: the reference salary of a retirement's indemnity (voluntary or a mise à la retraite, the
 * latter's agreed amount too), none for a dismissal for a misconduct, and the fixed-term contract's gross pay of
 * one broken early by the employer. A seasonal contract has no end-of-contract indemnity (step 9D.4). Anything else stays out of the card and out of the engine's input.
 */
final readonly class LastPayslipEntries
{
    public function __construct(
        public bool $compensatoryLeave = false,
        public bool $fixedTermGross = false,
        public bool $severance = false,
        public bool $agreed = false,
        /** The annual bonus of the agreement is due this month (step 9E.3): not the end of a contract, but asked the same way. */
        public bool $annualBonus = false,
        /** That bonus is owed in proportion (step 9E.6): its base pay alone is asked, no absence. */
        public bool $bonusInPart = false,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    /** @param list<PayrollItemSpec> $plan */
    public static function of(?ExitReason $reason, ?\DateTimeImmutable $exitOn, \DateTimeImmutable $month, array $plan, ?ExitGround $ground = null, bool $seasonal = false): self
    {
        if (null === $reason || null === $exitOn || $exitOn < $month || $exitOn > PayslipBook::payDay($month)) {
            return self::none();
        }
        $bases = array_map(static fn (PayrollItemSpec $spec): PayrollBase => $spec->base, $plan);
        $severance = match ($reason) {
            ExitReason::PersonalDismissal => true !== $ground?->isMisconduct() && \in_array(PayrollBase::Dismissal, $bases, true),
            ExitReason::EconomicDismissal => \in_array(PayrollBase::Dismissal, $bases, true),
            ExitReason::ConventionalTermination => \in_array(PayrollBase::ConventionalBreak, $bases, true),
            ExitReason::MandatoryRetirement => \in_array(PayrollBase::MandatoryRetirement, $bases, true),
            ExitReason::Retirement => \in_array(PayrollBase::RetirementDeparture, $bases, true),
            default => false,
        };
        $fixedTerm = ExitReason::FixedTermEnd === $reason || (ExitReason::EarlyTermination === $reason && ExitGround::EmployerInitiative === $ground);

        return new self(
            \in_array(PayrollBase::LeaveCompensation, $bases, true),
            $fixedTerm && !$seasonal && \in_array(PayrollBase::FixedTermEnd, $bases, true),
            $severance,
            $severance && \in_array($reason, [ExitReason::ConventionalTermination, ExitReason::MandatoryRetirement], true),
        );
    }

    public function withAnnualBonus(bool $due, bool $inPart = false): self
    {
        return clone($this, ['annualBonus' => $due, 'bonusInPart' => $inPart]);
    }

    /** Something more for the end of a contract. */
    public function any(): bool
    {
        return $this->compensatoryLeave || $this->fixedTermGross || $this->severance;
    }
}
