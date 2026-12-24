<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayrollRateSource;
use App\Service\Payroll\Agreement\Clause\MealBenefitClause;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Payroll\Engine\PayslipPresence;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The meals an agreement owes in a month (step 9D.3; 1979, art. 35: two for a day of more than five hours, one otherwise),
 * proposed from the days worked, pure: the working days of the contract in the month - Monday to Friday, public holidays off, as
 * everywhere else (PayslipMonth), but those entered as worked (step 9D.4) -, less the paid leave and the absences entered, in days of the contract's hours. A day partly
 * worked counts for the hours left of it. Peyra does not know the real schedule: the number is entered on a rubrique, where it is
 * changed. The two rubriques are the plan's, recognised by the clause they read: the meals provided, and the indemnity.
 */
final readonly class MealProposal
{
    /** The standard rubriques, which a payslip's line names by its code alone. */
    public const string BENEFIT = '1411';
    public const string INDEMNITY = '1420';

    private function __construct(
        /** Whole days worked. */
        public int $days,
        public int $mealsPerDay,
        /** The meals of a day partly worked, null without one. */
        public ?int $partDayMeals,
        public string $benefit,
        public string $indemnity,
    ) {
    }

    /**
     * @param list<PayrollItemSpec> $plan
     *
     * @return ?self null when the plan lacks one of the two rubriques
     */
    public static function of(MealBenefitClause $clause, PayslipMonth $month, BigDecimal $monthlyHours, PayslipElements $elements, array $plan): ?self
    {
        $codes = [];
        $absent = $elements->paidLeave->hours ?? BigDecimal::zero();
        foreach ($plan as $spec) {
            $rate = $spec->employeeRate;
            if (PayrollRateSource::Agreement === $rate->getSource() && AgreementClauseType::MealBenefit->value === $rate->getReferenceKey()) {
                $codes[(string) $rate->getReferencePath()] = $spec->code;
            }
            if (PayslipPresence::isAbsence($spec)) {
                $absent = $absent->plus($elements->quantities[$spec->code] ?? BigDecimal::zero());
            }
        }
        if (!isset($codes[''], $codes[MealBenefitClause::INDEMNITY])) {
            return null;
        }
        $days = 0;
        for ($day = $month->from; $day <= $month->to; $day = $day->modify('+1 day')) {
            $workedHoliday = (int) $day->format('N') < 6 && true === ($elements->publicHolidays[$day->format('Y-m-d')] ?? null)?->isWorked();
            $days += WorkingDays::isWorking($day) || $workedHoliday ? 1 : 0;
        }
        $daily = SickPayMonth::dailyHours($monthlyHours);
        // Hours of absence are entered with two decimals: a hundredth of a day is no day of work.
        $worked = BigDecimal::of($days)->minus($absent->dividedBy($daily, 2, RoundingMode::HalfUp));
        $worked = $worked->isNegative() ? BigDecimal::zero() : $worked;
        $whole = $worked->toScale(0, RoundingMode::Down);
        $part = $worked->minus($whole);

        return new self($whole->toInt(), $clause->mealsOf($daily), $part->isZero() ? null : $clause->mealsOf($part->multipliedBy($daily)), $codes[''], $codes[MealBenefitClause::INDEMNITY]);
    }

    public function meals(): int
    {
        return $this->days * $this->mealsPerDay + ($this->partDayMeals ?? 0);
    }

    /** The elements with every meal of the proposal provided, or compensated; the other rubrique loses its number. */
    public function fill(PayslipElements $elements, bool $provided): PayslipElements
    {
        return $elements->withProposedHours([$this->benefit, $this->indemnity], 0 === $this->meals() ? [] : [$provided ? $this->benefit : $this->indemnity => BigDecimal::of($this->meals())]);
    }

    /**
     * What the « Contrôles » card says of the meals: a payslip without any is to check, never a fault - the month may have no day
     * worked.
     *
     * @return array{found: bool, text: string}
     */
    public static function control(string $idcc, Payslip $payslip): array
    {
        $count = [self::BENEFIT => 0, self::INDEMNITY => 0];
        foreach ($payslip->rows as $row) {
            if (isset($count[$row->code]) && null !== $row->base) {
                $count[$row->code] += $row->base->toScale(0, RoundingMode::HalfUp)->toInt();
            }
        }
        [$provided, $compensated] = array_values($count);
        if (0 === $provided + $compensated) {
            return ['found' => false, 'text' => \sprintf('Nourriture : aucun repas sur le bulletin, alors que la convention (IDCC %s) nourrit ou indemnise chaque salarié présent aux heures des repas', $idcc)];
        }

        return ['found' => true, 'text' => \sprintf('Nourriture de la convention : %s', implode(' et ', array_filter([
            0 === $provided ? null : \sprintf('%d repas fourni%s', $provided, $provided > 1 ? 's' : ''),
            0 === $compensated ? null : \sprintf('%d repas indemnisé%s', $compensated, $compensated > 1 ? 's' : ''),
        ])))];
    }
}
