<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Entity\Payroll\Employee;
use App\Entity\Payroll\MonthlyPayslip;
use App\Enum\Payroll\FiledHours;
use App\Enum\Payroll\PayrollBase;
use App\Service\Payroll\Agreement\AgreementAnnualBonus;
use App\Service\Payroll\Agreement\Clause\PaidBreakClause;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipPresence;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The absences of the twelve months before the annual bonus and their base pay (step 9E.3), read on the validated payslips, pure: the
 * hours of unpaid absence, in days of the contract's hours, and the base salary with its paid break less those hours. Sickness is left
 * aside, the text counting it only when the employer does not complete it; a month without a payslip counts at the fiche's salary. The
 * figures are proposed: the payslip keeps what is entered. For a bonus in proportion (step 9E.6) the base pay alone is read, over the
 * months of its period: the validated payslips', the fiche's days for the others - the contract's last month first of all.
 */
final readonly class AnnualBonusProposal
{
    /** The rubrique of the standard plan a sick leave takes its hours off with. */
    private const string SICK_ABSENCE = '1210';

    private function __construct(
        /** The rubrique of the bonus, whose number and amount are filled. */
        public string $code,
        public BigDecimal $days,
        public Money $gross,
        /** The validated payslips read, twelve at most. */
        public int $payslips,
        public int $neutralDays,
        /** The base pay the fiche gives the period of a bonus in proportion; null for the bonus of a contract in force. */
        public ?Money $inPart = null,
    ) {
    }

    /**
     * @param list<MonthlyPayslip>  $payslips the validated ones of the twelve months before that one
     * @param list<PayrollItemSpec> $plan
     *
     * @return ?self null when the plan has no rubrique for the bonus
     */
    public static function of(AgreementAnnualBonus $bonus, ?PaidBreakClause $break, Employee $employee, \DateTimeImmutable $month, array $payslips, array $plan): ?self
    {
        $specs = [];
        $code = null;
        foreach ($plan as $spec) {
            $specs[$spec->code] = $spec;
            $code = PayrollBase::AnnualBonus === $spec->base ? $spec->code : $code;
        }
        if (null === $code) {
            return null;
        }
        $read = [];
        foreach ($payslips as $payslip) {
            $read[$payslip->getMonth()->format('Y-m')] = PayslipSnapshot::fromArray($payslip->getFrozen() ?? [])->rows;
        }
        $months = 12;
        if (null !== $bonus->until) {
            $months = ((int) $month->format('Y') - (int) $bonus->reference->format('Y')) * 12 + (int) $month->format('n') - (int) $bonus->reference->format('n');
        }
        $days = BigDecimal::zero();
        $gross = null !== $bonus->until && $bonus->until >= $month ? AgreementAnnualBonus::basePay($break, $employee, max($month, $bonus->reference), $bonus->until) : Money::zero();
        for ($i = 1; $i <= $months; ++$i) {
            $first = $month->modify(\sprintf('-%d months', $i));
            $last = $first->modify('last day of this month');
            if ($employee->getHiredOn() > $last) {
                continue;
            }
            $paid = PayslipEmployee::at($employee, $last);
            if (!isset($read[$first->format('Y-m')])) {
                $gross = $gross->plus($paid->baseSalary)->plus(AgreementAnnualBonus::breakOf($break, $paid->monthlyHours, $paid));
                continue;
            }
            foreach ($read[$first->format('Y-m')] as $row) {
                $spec = $specs[$row->code] ?? null;
                if (null === $spec || self::SICK_ABSENCE === $row->code || !(true === FiledHours::of($spec)?->isSalary() || PayslipPresence::isAbsence($spec))) {
                    continue;
                }
                $gross = $gross->plus($row->employeeAmount);
                if (FiledHours::Absence === FiledHours::of($spec) && null !== $row->base) {
                    $days = $days->plus($row->base->dividedBy(SickPayMonth::dailyHours($paid->monthlyHours), 2, RoundingMode::HalfUp));
                }
            }
        }

        return new self($code, $days, $gross, \count($read), $bonus->clause->neutralDays, null === $bonus->until ? null : $bonus->base);
    }

    /** Beyond the days the text leaves aside: the bonus is a twelfth of the year's base pay. */
    public function isBeyond(): bool
    {
        return $this->days->isGreaterThan($this->neutralDays);
    }

    public function daysText(): string
    {
        return FrenchFormat::number($this->days);
    }

    /** The elements with the absences and the year's base pay of the proposal. */
    public function fill(PayslipElements $elements): PayslipElements
    {
        if (null !== $this->inPart) {
            return $elements->withProposed($this->code, null, $this->gross);
        }

        return $elements->withProposed($this->code, $this->days->isZero() ? null : $this->days, $this->isBeyond() ? $this->gross : null);
    }

    /** What the « Contrôles » card says when the payslips count more absences than what is entered; null when nothing is missing. */
    public function control(PayslipElements $elements): ?string
    {
        if (null !== $this->inPart) {
            return isset($elements->amounts[$this->code]) || $this->gross->equals($this->inPart)
                ? null
                : \sprintf('Prime annuelle au prorata : la fiche donne %s de brut de base sur la période de référence, les bulletins validés %s ; reprenez ce montant si les absences ne sont pas de celles que la convention laisse de côté', FrenchFormat::amountInEuros($this->inPart), FrenchFormat::amountInEuros($this->gross));
        }
        $entered = $elements->quantities[$this->code] ?? BigDecimal::zero();

        return $this->isBeyond() && !$entered->isGreaterThan($this->neutralDays)
            ? \sprintf('Prime annuelle : les bulletins validés comptent %s jours d’absence non rémunérée, plus que les %d jours de la convention ; saisissez-les, la prime est alors le douzième du brut de base des douze mois', $this->daysText(), $this->neutralDays)
            : null;
    }
}
