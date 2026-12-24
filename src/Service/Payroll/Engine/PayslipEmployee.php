<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the payslip engine knows of an employee (lot 4, step 4.3): the terms in force on the
 * payslip's day, read once from the fiche, the withholding rate the tax office sent (null: none,
 * the neutral rate applies), the days the contract starts and ends (step 4.3d: a month the
 * contract does not cover whole; the start also says which regime an apprentice's exemption follows,
 * step 4.3e) and why it ends (step 4.3e: the indemnities of the last payslip) - with, step 4.8a, the day it was
 * notified (the seniority of the legal indemnity is read on it), the term a fixed-term contract named (the damages
 * of its early termination), what qualifies the exit (ExitGround), the day the employer waived the notice from, and
 * whether a conventional termination's employee is entitled to a pension. A value, so that the engine stays a
 * function of its arguments; tests write it by hand.
 *
 * Step 9D.2: under a collective time above the legal one (IDCC 1979, 39 hours a week), the monthly hours of the contract
 * (169) hold structural overtime (17.33) the base salary does not pay (under()). The hourly rate is the base salary's on the
 * other hours; the pay of a month is the two together, and an hour or a day of absence is worth its share of it (L3121-31).
 * Without structural hours the two rates and the two salaries are one.
 * Step 9E.1: the paid break of the contract's hours (IDCC 2216) is of that pay too, an hour of absence takes its break with it; its time is no
 * hour of the contract, and the hourly rate stays the base salary's.
 */
final readonly class PayslipEmployee
{
    public BigDecimal $monthlyHours;
    /** The structural overtime inside the monthly hours. */
    public BigDecimal $structuralHours;
    /** What the payslip pays for them: the engine's to say (PayslipCalculator). */
    public Money $structuralPay;
    /** What the payslip pays for the break of the contract's hours: the engine's to say too. */
    public Money $breakPay;

    public function __construct(
        public string $name,
        public bool $executive,
        public ContractType $contractType,
        BigDecimal|string $monthlyHours,
        public Money $baseSalary,
        public ?BigDecimal $withholdingRate = null,
        public ?\DateTimeImmutable $hiredOn = null,
        public ?\DateTimeImmutable $leavesOn = null,
        public ?ExitReason $exitReason = null,
        public ?\DateTimeImmutable $notifiedOn = null,
        public ?\DateTimeImmutable $contractEndsOn = null,
        public ?ExitGround $exitGround = null,
        public ?\DateTimeImmutable $noticeWaivedFrom = null,
        public bool $pensionEntitled = false,
        /** The guaranteed public holidays read it (step 9D.4): an apprentice under 18 is paid twice the one they work. */
        public ?\DateTimeImmutable $bornOn = null,
        /** A seasonal contract's whole months of earlier ones in the company (Employee::$seasonMonthsBefore); null: not seasonal. */
        public ?int $seasonMonthsBefore = null,
        /** The days a year of a forfait in days (EmploymentTerms::$forfaitDays, step 9E.5): no hour is counted, neither overtime nor paid break. */
        public ?int $forfaitDays = null,
        /** The first term of a contract renewed, or the minimum period of one with no precise term (step 14.1); null: contractEndsOn is it. */
        public ?\DateTimeImmutable $contractInitialTerm = null,
    ) {
        $this->monthlyHours = BigDecimal::of($monthlyHours);
        $this->structuralHours = BigDecimal::zero();
        $this->structuralPay = Money::zero();
        $this->breakPay = Money::zero();
        if (!$this->monthlyHours->isPositive() || $baseSalary->isNegative() || true === $withholdingRate?->isNegative()
            || (null !== $hiredOn && null !== $leavesOn && $leavesOn < $hiredOn)) {
            throw new \InvalidArgumentException('An employee of a payslip works some hours for a salary that is not negative.');
        }
    }

    /** The employee as the fiche says on that day (Employee::termsAt()). */
    public static function at(Employee $employee, \DateTimeImmutable $day): self
    {
        $terms = $employee->termsAt($day);

        $rate = $employee->getWithholdingRate();

        return new self($employee->getFullName(), $terms->isExecutive(), $employee->getContractType(), $terms->getMonthlyHours(), $terms->getBaseSalary(), null === $rate ? null : BigDecimal::of($rate), $employee->getHiredOn(), $employee->getExitOn(), $employee->getExitReason(), $employee->getExitNotifiedOn(), $employee->getContractEndsOn(), $employee->getExitGround(), $employee->getExitNoticeWaivedFrom(), $employee->isExitPensionEntitled(), $employee->getBirthDate(), $employee->isSeasonal() ? $employee->getSeasonMonthsBefore() : null, $terms->getForfaitDays(), $employee->getContractInitialTerm());
    }

    public function isApprentice(): bool
    {
        return ContractType::Apprenticeship === $this->contractType;
    }

    /** A fixed-term contract for a seasonal job (L1242-2, 3°): no end-of-contract indemnity, no CPF-CDD contribution. */
    public function isSeasonal(): bool
    {
        return ContractType::FixedTerm === $this->contractType && null !== $this->seasonMonthsBefore;
    }

    /** The employee under the clauses of the agreement: its structural hours, read on the contract's. */
    public function under(?AgreementTerms $agreement): self
    {
        return clone($this, ['structuralHours' => $agreement?->overtimeBands()?->structuralHoursOf($this->monthlyHours) ?? BigDecimal::zero()]);
    }

    public function withStructuralPay(Money $pay): self
    {
        return clone($this, ['structuralPay' => $pay]);
    }

    public function withBreakPay(Money $pay): self
    {
        return clone($this, ['breakPay' => $pay]);
    }

    /** The hours the base salary pays: the contract's, less the structural ones (151.67 of 169). */
    public function baseHours(): BigDecimal
    {
        return $this->monthlyHours->minus($this->structuralHours);
    }

    /** The hourly rate of the contract, four decimals as the fiche and the payslip show it: base salary ÷ the hours it pays. */
    public function hourlyRate(): BigDecimal
    {
        return $this->baseSalary->toDecimal()->dividedBy($this->baseHours(), 4, RoundingMode::HalfUp);
    }

    /** The pay of a whole month: the base salary, the structural hours and the paid break. */
    public function monthlySalary(): Money
    {
        return $this->baseSalary->plus($this->structuralPay)->plus($this->breakPay);
    }

    /** An average hour of the month, premium included, four decimals: the pay of the month ÷ the contract's hours. */
    public function averageRate(): BigDecimal
    {
        return $this->monthlySalary()->toDecimal()->dividedBy($this->monthlyHours, 4, RoundingMode::HalfUp);
    }
}
