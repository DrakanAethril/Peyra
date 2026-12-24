<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;
use App\Entity\Payroll\MonthlyPayslip;
use App\Entity\Payroll\PayrollItem;
use App\Entity\Payroll\PayrollMonthClosure;
use App\Enum\Audit\AuditAction;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PayslipStatus;
use App\Enum\Payroll\PayslipUnit;
use App\Enum\Payroll\WorkingTime;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Payroll\Agreement\AgreementAnnualBonus;
use App\Service\Payroll\Agreement\AgreementAnnualMinimum;
use App\Service\Payroll\Agreement\AgreementApprenticePay;
use App\Service\Payroll\Agreement\AgreementLevelChoices;
use App\Service\Payroll\Agreement\AgreementMinimum;
use App\Service\Payroll\Agreement\AgreementModalityCheck;
use App\Service\Payroll\Agreement\AgreementOvertime;
use App\Service\Payroll\Agreement\AgreementReclassification;
use App\Service\Payroll\Agreement\AgreementSchemes;
use App\Service\Payroll\Agreement\AgreementSeverance;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\DismissalIndemnityClause;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Payroll\Agreement\PublicHolidayRights;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\SickPayFloor;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The payslips of the month (steps 4.4a and 4.4b), à la manière de Sage: the month paid, the employees
 * it pays (under contract on one day of it at least), each one's payslip of the month, and the one door
 * that writes them - the elements of the month and what was changed by hand, the validation that
 * freezes a payslip, its cancellation, its sending (simulated), the closing and reopening of the month.
 *
 * The month paid is the one after the last month closed, or, before any closing, the dossier's date's.
 * The calculation is the engine's alone (PayslipCalculator), on the fiche at the payslip's day - the
 * month's last day -, the dossier's plan and establishment, the regulatory values of that day and the
 * employee's year to date: the sum of their validated payslips of the calendar year before this month
 * (PayslipSnapshot::yearToDateOf()). A validated payslip is never calculated again: its frozen lines
 * are read.
 */
final readonly class PayslipBook
{
    public function __construct(
        private EmployeeRepository $employees,
        private MonthlyPayslipRepository $payslips,
        private PayrollItemRepository $items,
        private PayrollEstablishmentRepository $establishments,
        private RegulatoryReader $regulatory,
        private PayrollMonthClosureRepository $closures,
        private AuditTrail $auditTrail,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The first day of the month paid: the one after the last month closed, else the dossier's date's. */
    public function month(Dossier $dossier): \DateTimeImmutable
    {
        $last = $this->closures->findLast($dossier);

        return null === $last ? $dossier->getDossierDate()->modify('first day of this month') : $last->getMonth()->modify('first day of next month');
    }

    public function lastClosed(Dossier $dossier): ?PayrollMonthClosure
    {
        return $this->closures->findLast($dossier);
    }

    /** The day of the payslip: the month's last. */
    public static function payDay(\DateTimeImmutable $month): \DateTimeImmutable
    {
        return $month->modify('last day of this month');
    }

    /** Whether the contract covers at least one day of the month. */
    public static function paysIn(Employee $employee, \DateTimeImmutable $month): bool
    {
        $exit = $employee->getExitOn();

        return $employee->getHiredOn() <= self::payDay($month) && (null === $exit || $exit >= $month);
    }

    /** @return list<Employee> the employees the month pays, by name */
    public function employeesOf(Dossier $dossier, \DateTimeImmutable $month): array
    {
        $paid = array_values(array_filter($this->employees->findByDossier($dossier), static fn (Employee $e): bool => self::paysIn($e, $month)));
        usort($paid, static fn (Employee $a, Employee $b): int => [$a->getSortName(), $a->getRegistrationNumber()] <=> [$b->getSortName(), $b->getRegistrationNumber()]);

        return $paid;
    }

    /** @return array<int, MonthlyPayslip> by employee id */
    public function payslipsOf(Dossier $dossier, \DateTimeImmutable $month): array
    {
        return $this->payslips->findOfMonth($dossier, $month);
    }

    public function payslipOf(Employee $employee, \DateTimeImmutable $month): ?MonthlyPayslip
    {
        return $this->payslips->findOne($employee, $month);
    }

    /** @return list<PayrollItemSpec> */
    public function plan(Dossier $dossier): array
    {
        return array_map(static fn (PayrollItem $item): PayrollItemSpec => $item->spec(), $this->items->findPlan($dossier));
    }

    public function hasEstablishment(Dossier $dossier): bool
    {
        return null !== $this->establishments->findOfDossier($dossier);
    }

    /** @param list<PayrollItemSpec> $plan */
    public static function lastEntries(Employee $employee, \DateTimeImmutable $month, array $plan, ?AgreementAnnualBonus $bonus = null): LastPayslipEntries
    {
        return LastPayslipEntries::of($employee->getExitReason(), $employee->getExitOn(), $month, $plan, $employee->getExitGround(), $employee->isSeasonal())->withAnnualBonus(null !== $bonus, null !== $bonus?->until);
    }

    /** The annual bonus the dossier's agreement pays the employee on that month's payslip (step 9E.3), null when none is due. */
    public function annualBonus(Employee $employee, \DateTimeImmutable $month): ?AgreementAnnualBonus
    {
        return self::annualBonusOf($employee, $month, $this->establishments->findOfDossier($employee->getDossier())?->getAgreement(), $this->regulatory->of($employee->getDossier())->at(...));
    }

    /**
     * annualBonus() on the dossier's agreement, given.
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     */
    public static function annualBonusOf(Employee $employee, \DateTimeImmutable $month, ?CollectiveAgreement $agreement, \Closure $regulatoryAt): ?AgreementAnnualBonus
    {
        return null === $agreement ? null : AgreementAnnualBonus::of($agreement, AgreementTerms::at($agreement, $regulatoryAt(self::payDay($month))), $employee, $month);
    }

    /**
     * The absences and the base pay of the twelve months before the annual bonus, read on the validated payslips
     * (AnnualBonusProposal); null when no bonus is due.
     *
     * @param list<PayrollItemSpec> $plan
     */
    public function annualBonusProposal(Employee $employee, \DateTimeImmutable $month, array $plan): ?AnnualBonusProposal
    {
        $bonus = $this->annualBonus($employee, $month);
        $agreement = $this->establishments->findOfDossier($employee->getDossier())?->getAgreement();
        if (null === $bonus || null === $agreement) {
            return null;
        }
        $terms = AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at(self::payDay($month)));

        return AnnualBonusProposal::of($bonus, $terms->paidBreak(), $employee, $month, $this->payslips->findValidatedBetween($employee, $month->modify('-12 months'), $month), $plan);
    }

    /** The employee's year to date before that month: their validated payslips of the calendar year, summed. */
    public function yearToDate(Employee $employee, \DateTimeImmutable $month): PayslipYearToDate
    {
        $months = [];
        $charged = [];
        foreach ($this->payslips->findValidatedBetween($employee, $month->modify('first day of january this year'), $month) as $payslip) {
            $months[] = PayslipSnapshot::monthFigures($payslip->getFrozen() ?? []);
            $charged[] = PayslipSnapshot::chargedBases($payslip->getFrozen() ?? []);
        }

        return PayslipSnapshot::yearToDateOf($months, $charged);
    }

    /**
     * The payslip as it stands: frozen when validated, else calculated from what it keeps; nothing before its first calculation.
     *
     * @return array{payslip: ?Payslip, refusal: ?string}
     */
    public function resultOf(MonthlyPayslip $payslip): array
    {
        $frozen = $payslip->getFrozen();
        if (null !== $frozen) {
            return ['payslip' => PayslipSnapshot::fromArray($frozen), 'refusal' => null];
        }
        if (PayslipStatus::ToDo === $payslip->getStatus()) {
            return ['payslip' => null, 'refusal' => null];
        }

        return $this->calculate($payslip->getEmployee(), $payslip->getMonth(), PayslipElements::fromArray($payslip->getElements()), $this->plan($payslip->getDossier()), PayslipAdjustments::fromArray($payslip->getAdjustments()));
    }

    /**
     * Calculates the payslip of that month from these elements and what was changed by hand, or says in
     * French why it cannot.
     *
     * @param list<PayrollItemSpec> $plan
     *
     * @return array{payslip: ?Payslip, refusal: ?string}
     */
    public function calculate(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, ?PayslipAdjustments $adjustments = null): array
    {
        $establishment = $this->establishments->findOfDossier($employee->getDossier());
        if (null === $establishment) {
            return ['payslip' => null, 'refusal' => 'L’établissement n’est pas renseigné : Paie et social › Paramètres de paie › Établissement.'];
        }
        try {
            $regulatory = $this->regulatory->of($employee->getDossier())->at(self::payDay($month));
            $yearToDate = $this->yearToDate($employee, $month);
            $legalSickPay = SickPayProposals::legalFloor($employee, $establishment->getAgreement(), $month, $elements->sickLeave, fn (): array => SickPayProposals::pastArrests($this->payslips, $employee, $month), $this->regulatory->of($employee->getDossier())->at(...));
        } catch (\InvalidArgumentException|\LogicException $error) {
            return ['payslip' => null, 'refusal' => $error->getMessage()];
        }

        return self::compute($employee, $month, $elements, $plan, $adjustments ?? PayslipAdjustments::none(), PayslipEstablishment::of($establishment), $establishment->getAgreement(), $regulatory, $yearToDate, $legalSickPay);
    }

    /**
     * calculate() on what it reads from the dossier, given: the establishment, its collective agreement, the regulatory
     * values of the payslip's day, the employee's year to date and the floor of a guaranteed net
     * (SickPayProposals::legalFloor()). The validator of a dossier built with Claude calculates the payslips of
     * employees in memory with it (step 10.4b).
     *
     * @param list<PayrollItemSpec> $plan
     *
     * @return array{payslip: ?Payslip, refusal: ?string}
     */
    public static function compute(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, PayslipAdjustments $adjustments, PayslipEstablishment $establishment, ?CollectiveAgreement $agreement, RegulatorySnapshot $regulatory, PayslipYearToDate $yearToDate, ?SickPayFloor $legalSickPay = null): array
    {
        $day = self::payDay($month);
        try {
            $terms = $employee->termsAt($day);
            $level = null === $agreement ? null : $terms->getAgreementLevel();
            $clauses = null === $agreement ? null : AgreementTerms::at($agreement, $regulatory);
            $input = new PayslipInput(
                PayslipEmployee::at($employee, $day),
                $elements->toVariables(self::lastEntries($employee, $month, $plan), $legalSickPay),
                $regulatory,
                $plan,
                $establishment,
                $yearToDate,
                $adjustments,
                $clauses,
                $level,
                null === $agreement || null === $level ? null : $agreement->getLevel($level)?->category,
                $terms->getWorkingTimeModality(),
                AgreementAnnualBonus::of($agreement, $clauses, $employee, $month),
            );

            return ['payslip' => PayslipCalculator::calculate($input), 'refusal' => null];
        } catch (\InvalidArgumentException|\LogicException $error) {
            return ['payslip' => null, 'refusal' => $error->getMessage()];
        }
    }

    /**
     * The cells of the payslip against the tool's calculation: at level 0, where the student types them,
     * which are still missing; where the tool calculates (G, B, A, and a template), which cells forced by
     * hand differ from the same payslip with nothing forced (review 4.7).
     *
     * @param list<PayrollItemSpec> $plan
     */
    public function entryCheck(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, PayslipAdjustments $adjustments, Payslip $payslip, array $plan, ?Assistance $assistance): PayslipEntryCheck
    {
        if (null !== $assistance && !$assistance->calculatesPayslip()) {
            return PayslipEntryCheck::of($payslip, null, $plan, true);
        }
        $reference = [] === $adjustments->forced ? $payslip : $this->calculate($employee, $month, $elements, $plan, new PayslipAdjustments($adjustments->removed, $adjustments->added))['payslip'];

        return PayslipEntryCheck::of($payslip, $reference, $plan, false);
    }

    /**
     * The « Contrôles » card of a calculated payslip (PayslipControls): the fiche on the payslip's day, the
     * SMIC and the ceiling of that day, the conventional minimum of the employee's level when the dossier
     * applies a collective agreement (an apprentice's reads it through their share), the general reduction
     * calculated and the cells forced that differ from the calculation.
     */
    public function controls(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, Payslip $payslip, PayslipEntryCheck $check): PayslipControls
    {
        return self::controlsOf($employee, $month, $elements, $payslip, $check->gaps(), $this->establishments->findOfDossier($employee->getDossier())?->getAgreement(), $this->regulatory->of($employee->getDossier())->at(...), $this->annualBonusProposal($employee, $month, $this->plan($employee->getDossier()))?->control($elements), $this->otherPayOfYear($employee, $month, $payslip));
    }

    /**
     * What the year's payslips, this one included, pay besides the base salary under a forfait in days (step 9E.5), on the payslip
     * that checks the year; null otherwise.
     */
    private function otherPayOfYear(Employee $employee, \DateTimeImmutable $month, Payslip $payslip): ?Money
    {
        if (!self::endsTheYear($employee, $month) || null === $employee->termsAt(self::payDay($month))->getForfaitDays()) {
            return null;
        }
        $plan = $this->plan($employee->getDossier());
        $pay = AgreementAnnualMinimum::otherPayOf($payslip->rows, $plan);
        foreach ($this->payslips->findValidatedBetween($employee, $month->modify('first day of january this year'), $month) as $before) {
            if (null !== $employee->termsAt(self::payDay($before->getMonth()))->getForfaitDays()) {
                $pay = $pay->plus(AgreementAnnualMinimum::otherPayOf(PayslipSnapshot::fromArray($before->getFrozen() ?? [])->rows, $plan));
            }
        }

        return $pay;
    }

    /** Whether that month's payslip is the last of the calendar year or of the contract. */
    private static function endsTheYear(Employee $employee, \DateTimeImmutable $month): bool
    {
        $exit = $employee->getExitOn();

        return 12 === (int) $month->format('n') || (null !== $exit && $exit <= self::payDay($month));
    }

    /**
     * The nature and volume of the forfait of the employee's modality on the payslip's day, as the payslip says it
     * (WorkingTimeModality::forfaitMention()), or of the forfait in days of their own contract (step 9E.5); null without either.
     */
    public function forfaitMention(Employee $employee, \DateTimeImmutable $month): ?string
    {
        $day = self::payDay($month);
        $agreement = $this->establishments->findOfDossier($employee->getDossier())?->getAgreement();
        $days = $employee->termsAt($day)->getForfaitDays();
        if (null !== $days) {
            return WorkingTimeModality::daysMention($days);
        }
        if (null === $agreement) {
            return null;
        }

        return AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at($day))->workingTimeForfaits()?->modality($employee->termsAt($day)->getWorkingTimeModality())?->forfaitMention();
    }

    /**
     * The convention's own bands of overtime the month's payslip follows (step 9B.5b); null without them, and for a
     * part-time employee, whose hours beyond the contract are complementary. With structural hours (1979, step 9D.2), the hours
     * entered start after them (OvertimeBandsClause::beyond()).
     */
    public function overtimeBands(Employee $employee, \DateTimeImmutable $month): ?OvertimeBandsClause
    {
        $day = self::payDay($month);
        $agreement = $this->establishments->findOfDossier($employee->getDossier())?->getAgreement();
        if (null === $agreement || WorkingTime::PartTime === $employee->termsAt($day)->getWorkingTime()) {
            return null;
        }
        $clause = AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at($day))->overtimeBands();

        return null === $clause || [] === $clause->own ? null : $clause->beyond(BigDecimal::of($employee->termsAt($day)->getMonthlyHours()));
    }

    /**
     * The public holidays of the month under an agreement that guarantees some (1979, step 9D.4), null otherwise or in a month
     * without one.
     */
    public function publicHolidays(Employee $employee, \DateTimeImmutable $month): ?PublicHolidayMonth
    {
        return self::publicHolidaysOf($employee, $month, $this->establishments->findOfDossier($employee->getDossier())?->getAgreement(), $this->regulatory->of($employee->getDossier())->at(...));
    }

    /**
     * publicHolidays() on the dossier's agreement, given.
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     */
    public static function publicHolidaysOf(Employee $employee, \DateTimeImmutable $month, ?CollectiveAgreement $agreement, \Closure $regulatoryAt): ?PublicHolidayMonth
    {
        if (null === $agreement) {
            return null;
        }
        $day = self::payDay($month);
        $rights = PublicHolidayRights::of(AgreementTerms::at($agreement, $regulatoryAt($day))->publicHolidays(), PayslipEmployee::at($employee, $day));

        return PublicHolidayMonth::of($rights, new PayslipMonth($day, $employee->getHiredOn(), $employee->getExitOn()));
    }

    /** The guaranteed public holidays the year's validated payslips before that month granted (step 9D.4), null without such a guarantee. */
    public function publicHolidayCount(Employee $employee, \DateTimeImmutable $month): ?PublicHolidayCount
    {
        return $this->publicHolidayCountOn($employee, $this->establishments->findOfDossier($employee->getDossier())?->getAgreement(), $this->payslips->findValidatedBetween($employee, $month->modify('first day of january this year'), $month), self::payDay($month));
    }

    /** Whether the dossier's agreement pays a sick leave by what it comes from (2216, step 9E.6): the « Absences » card asks it. */
    public function readsSickLeaveNature(Dossier $dossier, \DateTimeImmutable $day): bool
    {
        $agreement = $this->establishments->findOfDossier($dossier)?->getAgreement();

        return null !== $agreement && true === AgreementTerms::at($agreement, $this->regulatory->of($dossier)->at($day))->sickPay()?->readsTheNature();
    }

    /**
     * The same for every employee with a payslip validated in the year of that day, up to that day, by name.
     *
     * @return list<array{employee: Employee, count: PublicHolidayCount}>
     */
    public function publicHolidayCounts(Dossier $dossier, \DateTimeImmutable $day): array
    {
        $agreement = $this->establishments->findOfDossier($dossier)?->getAgreement();
        if (null === $agreement || null === AgreementTerms::at($agreement, $this->regulatory->of($dossier)->at($day))->publicHolidays()?->guaranteed) {
            return [];
        }
        $payslips = [];
        foreach ($this->payslips->findValidatedOfYear($dossier, $day) as $payslip) {
            $payslips[(int) $payslip->getEmployee()->getId()][] = $payslip;
        }
        $counts = [];
        foreach ($payslips as $own) {
            $count = $this->publicHolidayCountOn($own[0]->getEmployee(), $agreement, $own, self::payDay($own[\count($own) - 1]->getMonth()));
            if (null !== $count) {
                $counts[] = ['employee' => $own[0]->getEmployee(), 'count' => $count];
            }
        }

        return $counts;
    }

    /** @param list<MonthlyPayslip> $payslips */
    private function publicHolidayCountOn(Employee $employee, ?CollectiveAgreement $agreement, array $payslips, \DateTimeImmutable $day): ?PublicHolidayCount
    {
        $rights = null === $agreement ? null : PublicHolidayRights::of(AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at($day))->publicHolidays(), PayslipEmployee::at($employee, $day));

        return null === $rights ? null : PublicHolidayCount::of($rights, array_map(static fn (MonthlyPayslip $payslip): array => [
            'month' => PublicHolidayMonth::of($rights, new PayslipMonth($payslip->getMonth(), $employee->getHiredOn(), $employee->getExitOn())),
            'entries' => PayslipElements::fromArray($payslip->getElements())->publicHolidays,
        ], $payslips));
    }

    /**
     * The meals the agreement owes the employee this month (MealProposal, step 9D.3), from the elements entered; null without the
     * clause or its rubriques.
     *
     * @param list<PayrollItemSpec> $plan
     */
    public function meals(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan): ?MealProposal
    {
        $day = self::payDay($month);
        $agreement = $this->establishments->findOfDossier($employee->getDossier())?->getAgreement();
        $clause = null === $agreement ? null : AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at($day))->mealBenefit();

        return null === $clause ? null : MealProposal::of($clause, new PayslipMonth($day, $employee->getHiredOn(), $employee->getExitOn()), BigDecimal::of($employee->termsAt($day)->getMonthlyHours()), $elements, $plan);
    }

    /**
     * Whether the dossier's agreement gives the indemnities of the end of a contract a reference salary of its own (1486,
     * step 9C.2): the last payslip then asks it beside the law's.
     */
    public function hasConventionalReference(Employee $employee, \DateTimeImmutable $month): bool
    {
        $agreement = $this->establishments->findOfDossier($employee->getDossier())?->getAgreement();
        $clause = null === $agreement ? null : AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at(self::payDay($month)))->dismissalIndemnity();
        $references = null === $clause ? [] : array_map(static fn (DismissalIndemnityClause $terms): string => $terms->reference, [$clause, ...array_values($clause->byCategory)]);

        return \in_array(AgreementSeverance::AVERAGE_12_MONTHS, $references, true);
    }

    /**
     * The « Contrôles » card of a validated payslip, read again on what it froze (the automatic check of a construction,
     * step 10.10): its fiche, its elements and the values of its day; null before its validation.
     */
    public function standingControls(MonthlyPayslip $payslip): ?PayslipControls
    {
        $frozen = $payslip->getFrozen();
        if (null === $frozen) {
            return null;
        }
        $employee = $payslip->getEmployee();

        return self::controlsOf($employee, $payslip->getMonth(), PayslipElements::fromArray($payslip->getElements()), PayslipSnapshot::fromArray($frozen), 0, $this->establishments->findOfDossier($employee->getDossier())?->getAgreement(), $this->regulatory->of($employee->getDossier())->at(...), null, $this->otherPayOfYear($employee, $payslip->getMonth(), PayslipSnapshot::fromArray($frozen)));
    }

    /**
     * controls() on the dossier's agreement and the regulatory values of a day, given.
     *
     * @param ?string $bonusAbsences what the annual bonus lacks of the year's absences (AnnualBonusProposal::control())
     * @param ?Money $otherPay what the year pays besides the base salary (otherPayOfYear()); null: not read
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     */
    public static function controlsOf(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, Payslip $payslip, int $gaps, ?CollectiveAgreement $agreement, \Closure $regulatoryAt, ?string $bonusAbsences = null, ?Money $otherPay = null): PayslipControls
    {
        $day = self::payDay($month);
        $regulatory = $regulatoryAt($day);
        $at = PayslipEmployee::at($employee, $day)->under(null === $agreement ? null : AgreementTerms::at($agreement, $regulatory));
        $agreementMinimum = self::levelMinimum($employee, $agreement, $employee->termsAt($day)->getAgreementLevel(), $day, $regulatory);
        $apprentice = $at->isApprentice() ? self::apprenticeChecks($employee, $day, $at->baseSalary, $agreement, $agreementMinimum, $regulatory) : null;
        $ceiling = new PayslipMonth($day, $at->hiredOn, $at->leavesOn, $elements->unpaidDays)->ceiling($regulatory->decimal('social.pmss'));

        return PayslipControls::of($at->hourlyRate(), $at->baseSalary, $regulatory->decimal('social.smic_hourly'), $apprentice['minimum'] ?? null, $payslip->gross, $ceiling, $payslip->generalReduction, $gaps, $at->isApprentice() ? null : $agreementMinimum, $at->isApprentice() ? null : self::annualMinimum($employee, $agreement, $month, $regulatory, $regulatoryAt, $otherPay),
            null === $agreement ? null : AgreementOvertime::control(AgreementTerms::at($agreement, $regulatory), $payslip, WorkingTime::PartTime === $employee->termsAt($day)->getWorkingTime(), $month, $at->monthlyHours),
            null === $agreement || $at->isApprentice() ? [] : AgreementModalityCheck::of($agreement, AgreementTerms::at($agreement, $regulatory)->workingTimeForfaits(), $employee->termsAt($day), $regulatory->decimal('social.pmss')),
            null === $agreement ? [] : AgreementSchemes::of(AgreementTerms::at($agreement, $regulatory), $payslip->rows),
            $apprentice['agreement'] ?? null,
            null !== $agreementMinimum || null === $agreement || !self::readsAgreementMinimum($employee, $agreement, $day, $regulatory) ? null : AgreementReclassification::uncheckedMinimum($agreement, $employee->termsAt($day)->getAgreementLevel()),
            $apprentice['newYear'] ?? null,
            null === $agreement || null === AgreementTerms::at($agreement, $regulatory)->mealBenefit() ? null : MealProposal::control($agreement->getIdcc(), $payslip),
            null === $agreement ? [] : self::severanceChecks($employee, $month, $agreement, $regulatory),
            $bonusAbsences);
    }

    /**
     * On the contract's last payslip, what an indemnity depends on that the fiche does not say: the cases that take away the raise of
     * an economic dismissal, and what an executive had earned when he lost that status, kept some years (2216, annex III, 7.3).
     *
     * @return list<string>
     */
    private static function severanceChecks(Employee $employee, \DateTimeImmutable $month, CollectiveAgreement $agreement, RegulatorySnapshot $regulatory): array
    {
        $exit = $employee->getExitOn();
        if (null === $exit || $exit < $month || $exit > self::payDay($month)) {
            return [];
        }
        $clause = AgreementTerms::at($agreement, $regulatory)->dismissalIndemnity();
        $category = static fn (EmploymentTerms $terms): ?string => AgreementLevelChoices::categoryOf($agreement, $terms->getAgreementLevel())?->code;
        [$reason, $notifiedOn] = [$employee->getExitReason(), $employee->getExitNotifiedOn() ?? $exit];
        $checks = [];
        $lost = AgreementSeverance::formerStatus($clause, $reason, array_map(static fn (EmploymentTerms $terms): array => ['from' => $terms->getEffectiveFrom(), 'category' => $category($terms)], $employee->getTerms()), $notifiedOn);
        if (null !== $lost) {
            $checks[] = \sprintf('Licenciement moins de %d ans après la perte du statut de cadre (%s) : la convention (IDCC %s) garantit l’indemnité acquise ce jour-là, que Peyra ne calcule pas ; forcez-la si elle dépasse celle du bulletin', $lost['years'], $lost['on']->format('d/m/Y'), $agreement->getIdcc());
        }
        $extra = AgreementSeverance::economicExtra($clause?->of($category($employee->termsAt($exit))), $reason, $employee->getBirthDate(), $notifiedOn);
        if (null !== $extra) {
            $checks[] = \sprintf('Licenciement économique : indemnité majorée de %s par la convention (IDCC %s), sauf reclassement accepté, allocation chômage jusqu’à la retraite à taux plein, préretraite possible ou pension sans abattement ; dans un de ces cas, forcez l’indemnité sans la majoration', PayslipUnit::Percent->format($extra->multipliedBy(100)->strippedOfTrailingZeros()), $agreement->getIdcc());
        }

        return $checks;
    }

    /**
     * An apprentice's salary against the law's minimum and the agreement's. When a new year of contract begins inside the
     * month (step 12.1: a contract of 2 September), the salary is read at the new year's share when it reaches it; otherwise at the
     * share of the month's first day, which alone makes a fault, and `newYear` says what is missing from the anniversary on.
     *
     * @return array{minimum: Money, agreement: array{fault: bool, text: string}|null, newYear: ?string}
     */
    private static function apprenticeChecks(Employee $employee, \DateTimeImmutable $day, Money $baseSalary, ?CollectiveAgreement $agreement, ?AgreementMinimum $agreementMinimum, RegulatorySnapshot $regulatory): array
    {
        [$bornOn, $hiredOn] = [$employee->getBirthDate(), $employee->getHiredOn()];
        $checks = static function (bool $yearReached) use ($employee, $bornOn, $hiredOn, $day, $baseSalary, $agreement, $agreementMinimum, $regulatory): array {
            $minimum = PayslipControls::apprenticeMinimum($regulatory, $bornOn, $hiredOn, $day, true === $agreementMinimum?->aboveSmic ? $agreementMinimum->fullTime : null, $yearReached);
            $standing = PayslipControls::apprenticeStanding($bornOn, $hiredOn, $day, $yearReached);
            $pay = null === $agreement ? null : AgreementTerms::at($agreement, $regulatory)->apprenticePay();
            // The level of that year of contract when the agreement gives one (1979), whatever the fiche's.
            $yearLevel = $pay?->levelOf($standing['year']);
            $levelMinimum = null === $yearLevel ? $agreementMinimum : self::levelMinimum($employee, $agreement, $yearLevel, $day, $regulatory);

            return ['minimum' => $minimum, 'agreement' => null === $agreement || null === $levelMinimum ? null : AgreementApprenticePay::of($agreement, $pay, $levelMinimum, $baseSalary, $regulatory->decimal('social.smic_monthly'), $minimum, $standing)];
        };
        $standing = $checks(false);
        $year = PayslipControls::apprenticeStanding($bornOn, $hiredOn, $day, true)['year'];
        if ($year === PayslipControls::apprenticeStanding($bornOn, $hiredOn, $day)['year']) {
            return $standing + ['newYear' => null];
        }
        $reached = $checks(true);
        // The agreement's share first: it is only a fault above the law's.
        $missing = array_find([$reached['agreement'], PayslipControls::apprenticeLegal($baseSalary, $reached['minimum'])], static fn (?array $check): bool => true === ($check['fault'] ?? null));

        return null === $missing
            ? $reached + ['newYear' => null]
            : $standing + ['newYear' => \sprintf('%de année du contrat à partir du %s : %s', $year, FrenchFormat::date($hiredOn->modify(\sprintf('+%d years', $year - 1))), lcfirst($missing['text']))];
    }

    /** Whether the month's minimum reads the grid: always, but for an apprentice under 21 whose agreement has no share of its own (their minimum is the SMIC's). */
    private static function readsAgreementMinimum(Employee $employee, CollectiveAgreement $agreement, \DateTimeImmutable $day, RegulatorySnapshot $regulatory): bool
    {
        return ContractType::Apprenticeship !== $employee->getContractType()
            || PayslipControls::apprenticeStanding($employee->getBirthDate(), $employee->getHiredOn(), $day)['age'] >= 21
            || null !== AgreementTerms::at($agreement, $regulatory)->apprenticePay();
    }

    /**
     * The year's check of an annual conventional minimum (AgreementAnnualMinimum), on December's payslip or the contract's
     * last: each month of the year the contract covers, its terms and the clause read on its pay day. Null for a monthly
     * minimum, without an agreement, and on any other payslip. Under a forfait in days (step 9E.5), the months counted so.
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     */
    private static function annualMinimum(Employee $employee, ?CollectiveAgreement $agreement, \DateTimeImmutable $month, RegulatorySnapshot $regulatory, \Closure $regulatoryAt, ?Money $otherPay): ?AgreementAnnualMinimum
    {
        $exit = $employee->getExitOn();
        $inDays = null !== $employee->termsAt(self::payDay($month))->getForfaitDays();
        if (null === $agreement || !self::endsTheYear($employee, $month) || (!$inDays && true !== AgreementTerms::at($agreement, $regulatory)->minimumWage()?->isAnnual())) {
            return null;
        }
        $months = [];
        for ($first = $month->modify('first day of january this year'); $first <= $month; $first = $first->modify('first day of next month')) {
            if (!self::paysIn($employee, $first)) {
                continue;
            }
            $day = self::payDay($first);
            $terms = $employee->termsAt($day);
            $clause = AgreementTerms::at($agreement, $regulatoryAt($day))->minimumWage();
            if (null === $clause || null === $terms->getAgreementLevel() || (!$clause->isAnnual() && null === $terms->getForfaitDays())) {
                continue;
            }
            $calendar = new PayslipMonth($day, $employee->getHiredOn(), $exit);
            $months[] = ['clause' => $clause, 'level' => $terms->getAgreementLevel(), 'monthlyHours' => BigDecimal::of($terms->getMonthlyHours()), 'baseSalary' => $terms->getBaseSalary(), 'from' => $calendar->from, 'to' => $calendar->to, 'presentDays' => $calendar->presentDays, 'days' => $calendar->days, 'forfait' => null === $terms->getForfaitDays() ? null : ['days' => $terms->getForfaitDays(), 'months' => self::forfaitMonths($employee, $day)]];
        }

        return AgreementAnnualMinimum::of($months, $otherPay);
    }

    /** The whole months the employee has spent under a forfait in days at the level of that day, up to it. */
    private static function forfaitMonths(Employee $employee, \DateTimeImmutable $day): int
    {
        $since = $day;
        $level = $employee->termsAt($day)->getAgreementLevel();
        foreach (array_reverse($employee->getTerms()) as $terms) {
            if ($terms->getEffectiveFrom() > $day) {
                continue;
            }
            if (null === $terms->getForfaitDays() || $terms->getAgreementLevel() !== $level) {
                break;
            }
            $since = $terms->getEffectiveFrom();
        }
        $elapsed = $since->diff($day);

        return $elapsed->y * 12 + $elapsed->m;
    }

    /** The minimum of a level of the dossier's agreement for the employee's contract on that day, null without an agreement, a level or a grid in force. */
    private static function levelMinimum(Employee $employee, ?CollectiveAgreement $agreement, ?string $level, \DateTimeImmutable $day, RegulatorySnapshot $regulatory): ?AgreementMinimum
    {
        if (null === $agreement || null === $level) {
            return null;
        }
        $terms = AgreementTerms::at($agreement, $regulatory);
        $clause = $terms->minimumWage();

        $forfait = $employee->termsAt($day)->getForfaitDays();
        if (null !== $clause && null !== $forfait) {
            return AgreementMinimum::ofForfait($clause, $level, self::forfaitMonths($employee, $day), $forfait);
        }

        return null === $clause ? null : AgreementMinimum::of($clause, $level, BigDecimal::of($employee->termsAt($day)->getMonthlyHours()), $regulatory->decimal('social.smic_hourly'), $terms->workingTimeForfaits()?->modality($employee->termsAt($day)->getWorkingTimeModality()), $terms->overtimeBands(), $terms->paidBreak());
    }

    /** Keeps the elements and what was changed by hand on the payslip of the month (created at its first calculation) and marks it calculated; flushed by the caller. */
    public function record(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, PayslipAdjustments $adjustments): MonthlyPayslip
    {
        $payslip = $this->payslips->findOne($employee, $month);
        if (null === $payslip) {
            $payslip = new MonthlyPayslip($employee, $month);
            $this->entityManager->persist($payslip);
        }
        $payslip->calculated($elements->toArray(), $adjustments->toArray(), !$adjustments->isEmpty());

        return $payslip;
    }

    /**
     * Validates the payslip: calculated once more from what it keeps, then frozen on the dossier's date;
     * given the level, a payslip the student establishes (0) has every cell typed, and at B its « Contrôles »
     * card has no fault. Validated on the dossier's date, or on `$on` (the demonstration's months gone by).
     * Null when done, else why not, in French. Flushed by the caller.
     */
    public function validate(MonthlyPayslip $payslip, User|string $actor, ?Assistance $assistance = null, ?\DateTimeImmutable $on = null): ?string
    {
        if (!$payslip->getStatus()->isToValidate()) {
            return 'Ce bulletin n’est pas calculé : calculez-le avant de le valider.';
        }
        $employee = $payslip->getEmployee();
        $month = $payslip->getMonth();
        $result = $this->resultOf($payslip);
        if (null === $result['payslip']) {
            return $result['refusal'] ?? 'Ce bulletin ne se calcule pas.';
        }
        $dossier = $payslip->getDossier();
        if (null !== $assistance) {
            $elements = PayslipElements::fromArray($payslip->getElements());
            $check = $this->entryCheck($employee, $month, $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result['payslip'], $this->plan($dossier), $assistance);
            $refusal = $check->typedByStudent ? $check->validationRefusal() : ($assistance->blocksPayslipControls() ? $this->controls($employee, $month, $elements, $result['payslip'], $check)->refusal() : null);
            if (null !== $refusal) {
                return $refusal;
            }
        }
        $agreement = $this->establishments->findOfDossier($dossier)?->getAgreement();
        $payslip->validate(PayslipSnapshot::toArray($result['payslip'], $this->yearToDate($employee, $month), null === $agreement ? null : \sprintf('%s (IDCC %s)', $agreement->getTitle(), $agreement->getIdcc()), $this->forfaitMention($employee, $month), PayslipEmployment::ofTerms($employee->termsAt(self::payDay($month)))), $on ?? $dossier->getDossierDate());
        $this->auditTrail->inDossier($dossier, AuditAction::PayslipValidated, $actor, \sprintf('Bulletin de %s validé (%s) : net à payer %s', $employee->getFullName(), FrenchFormat::period($month), FrenchFormat::amountInEuros($result['payslip']->totals->netPay)), ['employee' => $employee->getRegistrationNumber(), 'month' => $month->format('Y-m')]);

        return null;
    }

    /**
     * Cancels the validation of a payslip of the month paid (« Annuler le bulletin »): it goes back to
     * what it keeps, calculated again at the next reading; the audit trail keeps what was validated.
     * Null when done, else why not. Flushed by the caller.
     */
    public function cancel(MonthlyPayslip $payslip, User $actor): ?string
    {
        $dossier = $payslip->getDossier();
        if (!$payslip->isValidated() || $payslip->getMonth() != $this->month($dossier)) {
            return 'Seul un bulletin validé du mois de paie ouvert s’annule.';
        }
        $employee = $payslip->getEmployee();
        $this->auditTrail->inDossier($dossier, AuditAction::PayslipCancelled, $actor, \sprintf('Validation du bulletin de %s annulée (%s)', $employee->getFullName(), FrenchFormat::period($payslip->getMonth())), ['employee' => $employee->getRegistrationNumber(), 'month' => $payslip->getMonth()->format('Y-m'), 'frozen' => $payslip->getFrozen()]);
        $payslip->cancelValidation(!PayslipAdjustments::fromArray($payslip->getAdjustments())->isEmpty());

        return null;
    }

    /** Sends the validated payslip to the employee - simulated: the day is kept, nothing leaves Peyra. Flushed by the caller. */
    public function send(MonthlyPayslip $payslip, User $actor): void
    {
        if (null !== $payslip->getSentOn()) {
            return;
        }
        $dossier = $payslip->getDossier();
        $payslip->send($dossier->getDossierDate());
        $this->auditTrail->inDossier($dossier, AuditAction::PayslipSent, $actor, \sprintf('Bulletin de %s (%s) envoyé au salarié (simulé)', $payslip->getEmployee()->getFullName(), FrenchFormat::period($payslip->getMonth())));
    }

    /**
     * What stops the month paid from being closed, in French: a payslip not validated, named. Empty when it can be.
     *
     * @return list<string>
     */
    public function closingRefusals(Dossier $dossier): array
    {
        $month = $this->month($dossier);
        $payslips = $this->payslipsOf($dossier, $month);
        $refusals = [];
        foreach ($this->employeesOf($dossier, $month) as $employee) {
            if (!($payslips[(int) $employee->getId()] ?? null)?->isValidated()) {
                $refusals[] = \sprintf('Le bulletin de %s n’est pas validé.', $employee->getFullName());
            }
        }

        return $refusals;
    }

    /** Closes the month paid, its payslips all validated; the next month is the one paid. Null when done, else why not. Flushed by the caller. */
    public function close(Dossier $dossier, User|string $actor): ?string
    {
        $refusals = $this->closingRefusals($dossier);
        if ([] !== $refusals) {
            return $refusals[0];
        }
        $month = $this->month($dossier);
        $this->entityManager->persist(new PayrollMonthClosure($dossier, $month, $dossier->getDossierDate()));
        $this->auditTrail->inDossier($dossier, AuditAction::PayrollMonthClosed, $actor, \sprintf('Paie %s close', FrenchFormat::ofPeriod($month)), ['month' => $month->format('Y-m')]);

        return null;
    }

    /**
     * Reopens the last month closed (a teacher's gesture, the controller's to check): refused while a
     * payslip of the month paid is validated, since its year to date reads the month closed. Null when
     * done, else why not. Flushed by the caller.
     */
    public function reopen(Dossier $dossier, User $actor): ?string
    {
        $last = $this->closures->findLast($dossier);
        if (null === $last) {
            return 'Aucun mois de paie n’est clos.';
        }
        $open = $this->month($dossier);
        foreach ($this->payslipsOf($dossier, $open) as $payslip) {
            if ($payslip->isValidated()) {
                return \sprintf('Des bulletins %s sont validés : annulez-les avant de rouvrir %s.', FrenchFormat::ofPeriod($open), FrenchFormat::period($last->getMonth()));
            }
        }
        $this->entityManager->remove($last);
        $this->auditTrail->inDossier($dossier, AuditAction::PayrollMonthReopened, $actor, \sprintf('Paie %s rouverte', FrenchFormat::ofPeriod($last->getMonth())), ['month' => $last->getMonth()->format('Y-m')]);

        return null;
    }
}
