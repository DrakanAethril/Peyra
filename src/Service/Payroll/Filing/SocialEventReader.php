<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\MonthlyPayslip;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\ContractBreaker;
use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Payroll\Declaration\DsnStatements;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Portal\WorkingDays;

/**
 * Reads what an event reported on the social portal would say today (lot 13, §§ 2.2, 2.3 and 6.6): the fiche, the exit
 * recorded, the validated payslips, the filings already made - and the dates typed. It calculates no pay and writes
 * nothing: SocialFilings files. Read inside the dossier's context.
 *
 * What prevents a report holds at every assistance level, and says why without the answer: a leave over another one, a
 * return without a leave reported or not before its end planned, an exit not recorded, not reached or not paid yet.
 */
final readonly class SocialEventReader
{
    private const string DUE_DAYS = 'social.dsn.event_due_days';

    public function __construct(
        private SocialFilingRepository $filings,
        private EmployeeRepository $employees,
        private MonthlyPayslipRepository $payslips,
        private DsnStatements $statements,
        private PayrollStatementsReader $reader,
        private RegulatoryReader $regulatory,
    ) {
    }

    public function events(Dossier $dossier): SocialEvents
    {
        return new SocialEvents($this->filings->findEvents($dossier));
    }

    /** The working days an event is reported within, at the dossier's date; null when the value is not installed. */
    public function dueDays(Dossier $dossier): ?int
    {
        try {
            return $this->regulatory->of($dossier)->at($dossier->getDossierDate())->integer(self::DUE_DAYS);
        } catch (MissingRegulatoryValue) {
            return null;
        }
    }

    /** @return list<Employee> the employees hired by the dossier's date, by name: whom an event may be about */
    public function employees(Dossier $dossier): array
    {
        $hired = array_values(array_filter($this->employees->findByDossier($dossier), static fn (Employee $employee): bool => $employee->getHiredOn() <= $dossier->getDossierDate()));
        usort($hired, static fn (Employee $one, Employee $other): int => [$one->getSortName(), $one->getRegistrationNumber()] <=> [$other->getSortName(), $other->getRegistrationNumber()]);

        return $hired;
    }

    /**
     * @param bool $typed whether the form was filled: its errors are then on the draft, else the sheet says only whose event it is and what prevents it
     *
     * @throws MissingRegulatoryValue
     */
    public function sheet(Dossier $dossier, EventDraft $draft, bool $typed = true): EventSheet
    {
        $today = $dossier->getDossierDate();
        $events = $this->events($dossier);
        $employee = array_find($this->employees($dossier), static fn (Employee $employee): bool => $employee->getRegistrationNumber() === $draft->employee);
        if (null === $employee) {
            if ($typed || '' !== $draft->employee) {
                $draft->errors['employee'] = 'Choisissez un salarié.';
            }

            return new EventSheet($draft->nature, $today);
        }
        $leaveFiling = SocialFilingNature::EarlyReturn === $draft->nature ? $events->find($draft->leave) : null;
        $leave = null === $leaveFiling ? null : array_find($events->leaves(), static fn (ReportedLeave $leave): bool => $leave->number === $leaveFiling->getNumber());
        $replaces = match ($draft->nature) {
            SocialFilingNature::EarlyReturn => null === $leaveFiling ? null : $events->returnFrom($leaveFiling),
            SocialFilingNature::ContractEnd => $events->endOf($draft->employee),
            default => self::taken($draft, $events),
        };
        $last = $events->lastOf($draft->nature, $draft->employee);
        $impediment = match ($draft->nature) {
            SocialFilingNature::EarlyReturn => null === $leave ? \sprintf('Aucun arrêt de travail accepté pour %s : signalez d’abord l’arrêt.', $employee->getFullName()) : null,
            SocialFilingNature::ContractEnd => $this->endImpediment($employee, $today),
            default => self::replacedImpediment($draft, $events),
        };
        if (null !== $impediment || !$typed) {
            return new EventSheet($draft->nature, $today, $employee, $leave, $replaces, $last, $impediment);
        }
        EventDraftRules::check($draft, $employee, $today);
        if ([] !== $draft->errors) {
            return new EventSheet($draft->nature, $today, $employee, $leave, $replaces, $last);
        }

        $content = match (true) {
            null !== $leave => $this->earlyReturn($dossier, $employee, $draft, $leave),
            SocialFilingNature::ContractEnd === $draft->nature => $this->contractEnd($dossier, $employee, self::date($draft, 'lastWorkedOn'), $draft->date('interviewOn'), ContractBreaker::tryFrom($draft->value('endedBy'))),
            default => $this->sickLeave($dossier, $employee, $draft),
        };
        $impediment = match (true) {
            $content instanceof FiledReturn => $content->returnOn > $content->leave->expectedEnd ? 'Une reprise à la date prévue ne se signale pas : l’arrêt signalé donne déjà sa fin.' : null,
            $content instanceof FiledSickLeave => self::overlapImpediment($content, $events, $replaces),
            default => null,
        };
        $dueOn = WorkingDays::after($content->knownOn(), $this->regulatory->of($dossier)->at($today)->integer(self::DUE_DAYS));

        return new EventSheet($draft->nature, $today, $employee, $leave, $replaces, $last, $impediment, $content, $dueOn, EventFilingControls::of($content, $today, $dueOn));
    }

    /** @return list<string> what changed in the dossier since an end of contract was reported, a sentence each: the filing stays what it said */
    public function changesSince(Dossier $dossier, FiledContractEnd $filed): array
    {
        $employee = $this->employees->findOneByNumber($dossier, $filed->person->number);
        if (null === $employee) {
            return [];
        }
        $exitOn = $employee->getExitOn();
        if (null === $exitOn) {
            return ['La sortie enregistrée a été annulée depuis le signalement.'];
        }
        if (FiledExit::between($employee, $exitOn, $exitOn)?->toArray() !== $filed->person->exit?->toArray()) {
            return ['La sortie enregistrée a changé depuis le signalement.'];
        }
        if (null === $this->lastPayslip($employee)) {
            return ['Le dernier bulletin n’est plus validé depuis le signalement.'];
        }
        $today = $this->contractEnd($dossier, $employee, $filed->end->lastWorkedOn, $filed->end->interviewOn, $filed->end->endedBy);
        $pay = static fn (FiledContractEnd $end): array => array_intersect_key($end->toArray(), ['months' => true, 'missing' => true, 'lastPay' => true, 'previousPay' => true]);

        return [
            ...($pay($today) === $pay($filed) ? [] : ['Les bulletins que le signalement déclare ont changé depuis.']),
            ...($today->person->toArray() === $filed->person->toArray() ? [] : ['La fiche du salarié a changé depuis le signalement.']),
        ];
    }

    /** @return ?array{filing: ?SocialFiling, rejected: ?SocialFiling, changes: list<string>, isOver: bool, dueOn: ?\DateTimeImmutable} where the report of an exit recorded stands, for the employee's end of contract (lot 13, § 6.7); `dueOn` while its delay runs */
    public function endReporting(Dossier $dossier, Employee $employee): ?array
    {
        $events = $this->events($dossier);
        $filing = $events->endOf($employee->getRegistrationNumber());
        $content = null === $filing ? null : $events->content($filing);
        $last = $events->lastOf(SocialFilingNature::ContractEnd, $employee->getRegistrationNumber());
        $exitOn = $employee->getExitOn();
        if (null === $exitOn && null === $filing) {
            return null;
        }
        $days = $this->dueDays($dossier);
        $dueOn = null === $days || null === $exitOn ? null : WorkingDays::after($exitOn, $days);

        return [
            'filing' => $filing,
            'rejected' => true === $last?->isAccepted() ? null : $last,
            'changes' => $content instanceof FiledContractEnd ? $this->changesSince($dossier, $content) : [],
            'isOver' => null !== $exitOn && $exitOn <= $dossier->getDossierDate(),
            'dueOn' => $dossier->getDossierDate() <= $dueOn ? $dueOn : null,
        ];
    }

    /** The filing of a sick leave this draft takes the place of: the one it names, or the one a rejected attempt meant to replace. */
    private static function taken(EventDraft $draft, SocialEvents $events): ?SocialFiling
    {
        $named = $events->find($draft->filing);
        if (null !== $named && !$named->isAccepted()) {
            $named = $events->find((string) $named->getReplacesNumber());
        }

        return null !== $named && $named->getNature() === $draft->nature && $named->getEmployeeNumber() === $draft->employee && $events->isInForce($named) ? $named : null;
    }

    private static function replacedImpediment(EventDraft $draft, SocialEvents $events): ?string
    {
        $named = $events->find($draft->filing);
        $replacement = null === $named ? null : $events->replacementOf($named);

        return null === $replacement ? null : \sprintf('Ce signalement est déjà remplacé par %s.', $replacement->getNumber());
    }

    private static function overlapImpediment(FiledSickLeave $content, SocialEvents $events, ?SocialFiling $replaces): ?string
    {
        foreach ($events->leavesTouching($content->leave->firstDay, $content->leave->expectedEnd, $content->person->number) as $other) {
            if ($other->number !== $replaces?->getNumber()) {
                return \sprintf('Un arrêt du %s au %s est déjà signalé pour %s (%s) : ouvrez-le pour le remplacer.', FrenchFormat::date($other->leave->firstDay), FrenchFormat::date($other->lastDay()), $content->person->name(), $other->number);
            }
        }

        return null;
    }

    private function endImpediment(Employee $employee, \DateTimeImmutable $today): ?string
    {
        $exitOn = $employee->getExitOn();

        return match (true) {
            null === $exitOn || null === $employee->getExitReason() => \sprintf('La sortie de %s n’est pas enregistrée : enregistrez-la d’abord, dans l’onglet Fin de contrat de sa fiche.', $employee->getFullName()),
            $today < $exitOn => \sprintf('Le contrat de %s court encore à la date du dossier : sa fin se signale une fois venue.', $employee->getFullName()),
            null === $this->lastPayslip($employee) => \sprintf('Validez d’abord le dernier bulletin de %s, %s : le signalement déclare ce qu’il paie.', $employee->getFullName(), FrenchFormat::ofPeriod($exitOn)),
            default => null,
        };
    }

    private function lastPayslip(Employee $employee): ?MonthlyPayslip
    {
        $exitOn = $employee->getExitOn();
        $payslip = null === $exitOn ? null : $this->payslips->findOne($employee, $exitOn->modify('first day of this month'));

        return true === $payslip?->isValidated() ? $payslip : null;
    }

    private function sickLeave(Dossier $dossier, Employee $employee, EventDraft $draft): FiledSickLeave
    {
        $leave = new FiledLeave(self::date($draft, 'firstDay'), self::date($draft, 'lastWorkedOn'), $draft->isTicked('workedOnFirstDay'), self::date($draft, 'expectedEnd'), self::date($draft, 'noticedOn'));
        [$employer, $person] = $this->parties($dossier, $employee, $leave->firstDay);

        return new FiledSickLeave($employer, $person, $leave);
    }

    private function earlyReturn(Dossier $dossier, Employee $employee, EventDraft $draft, ReportedLeave $leave): FiledReturn
    {
        $returnOn = self::date($draft, 'returnOn');
        [$employer, $person] = $this->parties($dossier, $employee, $returnOn);

        return new FiledReturn($employer, $person, $leave->number, $leave->leave, $returnOn);
    }

    private function contractEnd(Dossier $dossier, Employee $employee, \DateTimeImmutable $lastWorkedOn, ?\DateTimeImmutable $interviewOn, ?ContractBreaker $breaker): FiledContractEnd
    {
        $exitOn = $employee->getExitOn() ?? throw new \LogicException('An exit is recorded.');
        $reason = $employee->getExitReason() ?? throw new \LogicException('An exit has its reason.');
        $last = $this->lastPayslip($employee) ?? throw new \LogicException('The last payslip is validated.');
        $code = ContractEndCode::of($reason, $employee->getExitGround(), $breaker) ?? throw new \LogicException('Who broke the contract is known.');
        $plan = [];
        $chart = $this->reader->chart($dossier);
        $month = $last->getMonth();
        $age = $employee->getBirthDate()->diff($exitOn)->y;
        $window = FiledContractEnd::window($employee->getHiredOn(), $exitOn, $age);
        $payslips = [];
        foreach ($this->payslips->findValidatedBetween($employee, $window[0] ?? $month, $month->modify('+1 month')) as $payslip) {
            $payslips[$payslip->getMonth()->format('Y-m')] = $payslip;
        }
        [$months, $missing, $items] = [[], [], []];
        foreach ($window as $day) {
            $payslip = $payslips[$day->format('Y-m')] ?? null;
            if (null === $payslip) {
                $missing[] = $day;
                continue;
            }
            $paid = PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
            foreach ($paid->rows as $row) {
                $spec = $chart->item($row->code);
                if (null === $spec) {
                    continue;
                }
                $plan['r'.$row->code] = FiledItem::of($spec, null);
                if ($day >= $month->modify('-1 month')) {
                    $items['r'.$row->code] = $plan['r'.$row->code];
                }
            }
            $elements = PayslipElements::fromArray($payslip->getElements());
            $months[] = FiledMonthPay::of($day, $employee->getHiredOn(), $exitOn, $paid, $plan, $elements->sickLeave, $elements->unpaidDays);
        }
        ksort($items, \SORT_STRING);
        $previous = $payslips[$month->modify('-1 month')->format('Y-m')] ?? null;
        [$employer, $person] = $this->parties($dossier, $employee, $exitOn, PayslipSnapshot::forfaitOf($last->getFrozen() ?? []));
        $served = $employee->getHiredOn()->diff($exitOn->modify('+1 day'));

        return new FiledContractEnd(
            $employer, $person,
            new FiledEnd($exitOn, $code, $code->breaker(), $lastWorkedOn, $code->needsInterview() ? $interviewOn : null, FiledNotice::of($employee)),
            ['years' => $served->y, 'months' => $served->m, 'days' => $served->d], $age,
            $months, FiledContractEnd::runs($missing), FiledPay::of($last), null === $previous ? null : FiledPay::of($previous), array_values($items),
        );
    }

    /** @return array{FiledEmployer, FiledPerson} the employer, and the employee with the terms of that day and the exit when it is that day's */
    private function parties(Dossier $dossier, Employee $employee, \DateTimeImmutable $day, ?string $forfait = null): array
    {
        $establishment = $this->statements->establishment($dossier);
        $terms = $employee->termsAt($day);
        $conventional = DsnStatements::conventional($establishment?->getAgreement(), $terms);

        return [
            FiledEmployer::of($dossier->getCompany(), $establishment, $conventional['agreementCode'], $this->statements->legalHours($dossier, $day)),
            FiledPerson::person($employee, FiledContract::of($employee, $terms, $conventional, $forfait), FiledExit::between($employee, $day, $day)),
        ];
    }

    private static function date(EventDraft $draft, string $field): \DateTimeImmutable
    {
        return $draft->date($field) ?? throw new \LogicException('EventDraftRules checked this date.');
    }
}
