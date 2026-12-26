<?php

declare(strict_types=1);

namespace App\Service\Payroll\Employee;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;
use App\Enum\Audit\AuditAction;
use App\Enum\Payroll\ContractType;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Payroll\Agreement\AgreementLevelChoices;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\AgreementTrialPeriod;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Exit\ExitRules;
use App\Service\Payroll\Payslip\ValidatedPayslipLocks;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\DateValue;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door to a dossier's employees (Paie et social › Salariés, step 4.2a): checks an employee
 * as typed (EmployeeRules), creates, changes and deletes them - each gesture in the audit trail.
 * A change of the terms names its day: the terms of that day are corrected, or a new row of the
 * history starts there. The first terms always start on the day of hire, and follow it when it
 * moves; no later terms may start on or before it. Runs inside the dossier's context; the caller
 * checks DossierRightVoter::PAYROLL_ENTER and flushes.
 */
final readonly class EmployeeSheet
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EmployeeRepository $employees,
        private PayrollEstablishmentRepository $establishments,
        private AuditTrail $auditTrail,
        private MonthlyPayslipRepository $payslips,
        private RegulatoryReader $regulatory,
        private CollectiveAgreementRepository $agreements,
        private SocialFilingRepository $socialFilings,
    ) {
    }

    /** A draft for a new employee: the next matricule, a CDI from the dossier's date, full time, non-cadre. */
    public function blank(Dossier $dossier): EmployeeDraft
    {
        $highest = 0;
        foreach ($this->employees->findByDossier($dossier) as $employee) {
            if (1 === preg_match('/^S(\d+)$/', $employee->getRegistrationNumber(), $match)) {
                $highest = max($highest, (int) $match[1]);
            }
        }
        $draft = new EmployeeDraft();
        $draft->registrationNumber = 'S'.str_pad((string) ($highest + 1), 3, '0', \STR_PAD_LEFT);
        $draft->contractType = 'permanent';
        $draft->hiredOn = $dossier->getDossierDate()->format('Y-m-d');
        $draft->status = 'non_executive';
        $draft->workingTime = 'full_time';

        return $draft;
    }

    /** What may be saved, or null with the draft's errors filled. A new employee's terms start on the day of hire. */
    /**
     * With $hiringFields, the DPAE's fields are required (the assistance level, Assistance::requiresHiringDeclarationFields());
     * with $agreementFaults, a trial period beyond the agreement's is refused (Assistance::refusesAgreementFaults()).
     */
    public function check(EmployeeDraft $draft, Dossier $dossier, ?Employee $employee = null, bool $hiringFields = false, bool $agreementFaults = true): ?EmployeeFields
    {
        $establishment = $this->establishments->findOfDossier($dossier);
        if (null !== $employee && $this->followsItsLevel($draft, $employee, $dossier)) {
            // Emptied, the classification takes the new level's text (EmployeeRules).
            $draft->classification = '';
        }
        $filing = null === $employee || trim($draft->registrationNumber) === $employee->getRegistrationNumber() ? null : $this->socialFilings->acceptedNumberNaming($dossier, $employee->getRegistrationNumber());

        $fields = self::checkOf(
            $draft,
            $employee,
            $establishment?->getMonthlyHours(),
            $establishment?->getAgreement(),
            $this->regulatory->of($dossier)->at(...),
            function (string $number) use ($dossier, $employee): ?string {
                $holder = $this->employees->findOneByNumber($dossier, $number);

                return null === $holder || $holder === $employee ? null : $holder->getFullName();
            },
            $hiringFields,
            $agreementFaults,
        );
        if (null !== $filing) {
            // A filing knows the employee by this number, and so does the event that will correct it.
            $draft->errors['registrationNumber'] = \sprintf('Le matricule %s est déclaré dans la %s : il ne change plus.', $employee->getRegistrationNumber(), $filing);

            return null;
        }

        return $fields;
    }

    /**
     * Whether the classification typed is still the text of the level the terms leave (step 12.1): the level changes, the
     * text is the one the terms had, and it is the former level's own - of this agreement or of another one, the dossier's
     * may have changed since. A text written by hand (« Apprenti ») is not: it stays (keepsTypedClassification()).
     */
    private function followsItsLevel(EmployeeDraft $draft, Employee $employee, Dossier $dossier): bool
    {
        $before = $employee->termsAt(DateValue::parse($draft->termsFrom) ?? $dossier->getDossierDate());
        $level = $before->getAgreementLevel();
        if (null === $level || \in_array(trim($draft->agreementLevel), ['', $level], true) || trim($draft->classification) !== $before->getClassification()) {
            return false;
        }
        foreach ($this->agreements->findAllByIdcc() as $agreement) {
            if ($before->getClassification() === AgreementLevelChoices::classification($agreement, $level)) {
                return true;
            }
        }

        return false;
    }

    /** Whether these fields change the level and leave the classification printed on the payslip as it was: said once saved. Read before update(). */
    public static function keepsTypedClassification(Employee $employee, EmployeeFields $fields): bool
    {
        $before = $employee->termsAt($fields->termsFrom);

        return null !== $fields->agreementLevel && $fields->agreementLevel !== $before->getAgreementLevel()
            && '' !== $fields->classification && $fields->classification === $before->getClassification();
    }

    /**
     * check() on what it reads from the dossier, given (the validator of a dossier built with Claude plays it on employees
     * in memory, step 10.4b): the establishment's collective hours and agreement, the regulatory values of a day, and who
     * already holds a registration number (its name, null when nobody else does).
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     * @param callable(string): ?string                       $numberHolder
     */
    public static function checkOf(EmployeeDraft $draft, ?Employee $employee, ?string $collectiveHours, ?CollectiveAgreement $agreement, \Closure $regulatoryAt, callable $numberHolder, bool $hiringFields = false, bool $agreementFaults = true): ?EmployeeFields
    {
        $first = null === $employee ? null : $employee->getTerms()[0];
        if (null === $employee || ($first?->getEffectiveFrom()->format('Y-m-d') === $draft->termsFrom)) {
            // The first terms: they start on the day of hire, wherever it moves.
            $draft->termsFrom = $draft->hiredOn;
        }
        $termsFrom = null === $agreement ? null : DateValue::parse($draft->termsFrom);
        $terms = null === $agreement || null === $termsFrom ? null : AgreementTerms::at($agreement, $regulatoryAt($termsFrom));
        $fields = EmployeeRules::check($draft, $collectiveHours, $numberHolder, $hiringFields, $agreement, $terms?->workingTimeForfaits(), (null === $termsFrom ? null : self::overtimeBandsOf($agreement, $regulatoryAt, $termsFrom))?->legalFullTime($collectiveHours), self::forfaitDaysOf($agreement, $regulatoryAt));
        if (null !== $fields && $agreementFaults && null !== ($fault = self::trialPeriodFaultOf($agreement, $regulatoryAt, $fields->agreementLevel, $fields->trialPeriod, $fields->contractType, $fields->hiredOn))) {
            $draft->errors['trialPeriod'] = $fault;

            return null;
        }
        if (null === $fields || null === $employee) {
            return $fields;
        }
        foreach (\array_slice($employee->getTerms(), 1) as $later) {
            if ($later->getEffectiveFrom() <= $fields->hiredOn) {
                $draft->errors['hiredOn'] = \sprintf('Les conditions du contrat changent le %s : la date d’entrée précède ce jour.', FrenchFormat::date($later->getEffectiveFrom()));

                return null;
            }
        }

        return self::keepsTheExit($draft, $employee, $fields) ? $fields : null;
    }

    /**
     * The agreement's trial period (lot 9, step 9A.10) bounds what an open-ended contract writes for the category of
     * the level: a longer one is refused. Nothing without an agreement, a level, a period or a clause in force.
     */
    private function trialPeriodFault(Dossier $dossier, ?string $level, ?string $trialPeriod, ContractType $contractType, \DateTimeImmutable $hiredOn): ?string
    {
        return self::trialPeriodFaultOf($this->establishments->findOfDossier($dossier)?->getAgreement(), $this->regulatory->of($dossier)->at(...), $level, $trialPeriod, $contractType, $hiredOn);
    }

    /** @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt */
    private static function trialPeriodFaultOf(?CollectiveAgreement $agreement, \Closure $regulatoryAt, ?string $level, ?string $trialPeriod, ContractType $contractType, \DateTimeImmutable $hiredOn): ?string
    {
        $category = null === $agreement ? null : AgreementLevelChoices::categoryOf($agreement, $level);
        if (null === $agreement || null === $category || null === $trialPeriod || ContractType::Permanent !== $contractType) {
            return null;
        }
        $clause = AgreementTerms::at($agreement, $regulatoryAt($hiredOn))->trialPeriod();

        return null === $clause ? null : AgreementTrialPeriod::fault($clause, $category->code, $category->label, $trialPeriod, $hiredOn, null === $level ? null : $agreement->getLevel($level)?->coefficient, $level);
    }

    /**
     * What the fiche says of a trial period saved beyond the agreement's (step 9A.12, at a level that does not refuse it):
     * the same sentence as the refusal, read on the contract and the terms in force at the dossier's date.
     */
    public function trialPeriodWarning(Dossier $dossier, Employee $employee): ?string
    {
        return $this->trialPeriodFault($dossier, $employee->termsAt($dossier->getDossierDate())->getAgreementLevel(), $employee->getTrialPeriod(), $employee->getContractType(), $employee->getHiredOn());
    }

    /**
     * What the fiche says of the agreement's trial periods, one sentence per category (« Ouvriers et employés : 2 mois,
     * renouvelable une fois (1 mois au plus) »), null without an agreement or a clause.
     */
    public function trialPeriodHint(Dossier $dossier, \DateTimeImmutable $day): ?string
    {
        $agreement = $this->establishments->findOfDossier($dossier)?->getAgreement();
        $clause = null === $agreement ? null : AgreementTerms::at($agreement, $this->regulatory->of($dossier)->at($day))->trialPeriod();
        if (null === $agreement || null === $clause) {
            return null;
        }
        $lines = [];
        foreach ($agreement->getCategories() as $category) {
            $line = AgreementTrialPeriod::proposal($clause, $category->code);
            if (null !== $line) {
                $lines[] = $category->label.' : '.$line;
            }
        }

        return [] === $lines ? null : 'Convention (IDCC '.$agreement->getIdcc().') : '.implode(' ; ', $lines).'.';
    }

    /**
     * The modalities of the working time the fiche proposes on that day: the agreement's own (step 9C.1), none without the
     * clause - the field is then absent.
     *
     * @return list<array{value: string, label: string}>
     */
    public function modalityOptions(Dossier $dossier, \DateTimeImmutable $day): array
    {
        $agreement = $this->establishments->findOfDossier($dossier)?->getAgreement();
        $clause = null === $agreement ? null : AgreementTerms::at($agreement, $this->regulatory->of($dossier)->at($day))->workingTimeForfaits();

        return array_values(array_map(static fn (WorkingTimeModality $modality): array => ['value' => $modality->code, 'label' => $modality->label], $clause->modalities ?? []));
    }

    /** The days a year of the forfait in days whose minima the dossier's agreement gives (step 9E.5); null: the field is absent. */
    public function forfaitDays(Dossier $dossier): ?int
    {
        return self::forfaitDaysOf($this->establishments->findOfDossier($dossier)?->getAgreement(), $this->regulatory->of($dossier)->at(...));
    }

    /**
     * In the agreement's latest version known: the contract of a forfait may be older than the first minima Peyra holds.
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     */
    private static function forfaitDaysOf(?CollectiveAgreement $agreement, \Closure $regulatoryAt): ?int
    {
        return null === $agreement ? null : AgreementTerms::at($agreement, $regulatoryAt(new \DateTimeImmutable('2999-12-31')))->minimumWage()?->forfaitDays;
    }

    /** The monthly hours of a full time at the legal duration on that day, where the establishment's collective time is longer (step 9D.2). */
    public function legalFullTime(Dossier $dossier, \DateTimeImmutable $day): ?string
    {
        return $this->overtimeBands($dossier, $day)?->legalFullTime($this->establishments->findOfDossier($dossier)?->getMonthlyHours());
    }

    /** What the agreement says of the collective time, for terms that begin on that day. */
    public function overtimeBands(Dossier $dossier, \DateTimeImmutable $day): ?OvertimeBandsClause
    {
        return self::overtimeBandsOf($this->establishments->findOfDossier($dossier)?->getAgreement(), $this->regulatory->of($dossier)->at(...), $day);
    }

    /**
     * In force on that day, else in the latest version Peyra knows (step 15.1): terms older than the clause (1979, 1 April 2007) go
     * on under it, and the legal full time is one there too. What the month pays reads the clause of the month, never this.
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     */
    private static function overtimeBandsOf(?CollectiveAgreement $agreement, \Closure $regulatoryAt, \DateTimeImmutable $day): ?OvertimeBandsClause
    {
        return null === $agreement ? null : AgreementTerms::at($agreement, $regulatoryAt($day))->overtimeBands() ?? AgreementTerms::at($agreement, $regulatoryAt(new \DateTimeImmutable('2999-12-31')))->overtimeBands();
    }

    /**
     * What the payslip engine reads of the employee's terms on that day: their structural hours, the hours the base salary
     * pays, the hourly rate - under the agreement as it stands on the dossier's date.
     */
    public function payOn(Employee $employee, \DateTimeImmutable $day): PayslipEmployee
    {
        $agreement = $this->establishments->findOfDossier($employee->getDossier())?->getAgreement();

        return PayslipEmployee::at($employee, $day)->under(null === $agreement ? null : AgreementTerms::at($agreement, $this->regulatory->of($employee->getDossier())->at($employee->getDossier()->getDossierDate())));
    }

    /** An exit recorded (step 4.2c) must still hold with the contract as changed: ExitRules read again over it. */
    private static function keepsTheExit(EmployeeDraft $draft, Employee $employee, EmployeeFields $fields): bool
    {
        $exitOn = $employee->getExitOn();
        if (null === $exitOn) {
            return true;
        }
        if ($fields->termsFrom > $exitOn) {
            $draft->errors['termsFrom'] = \sprintf('Le contrat prend fin le %s : aucune condition ne commence après.', FrenchFormat::date($exitOn));

            return false;
        }
        $terms = $employee->getTerms();
        $latest = max($fields->termsFrom, $terms[array_key_last($terms) ?? 0]->getEffectiveFrom());
        $exit = ExitDraft::of($employee);
        if (null !== ExitRules::check($exit, $fields->contractType, $fields->hiredOn, $fields->contractEndsOn, $latest)) {
            return true;
        }
        $draft->errors['contractType'] = 'La sortie enregistrée ne tiendrait plus : '.lcfirst(implode(' ', $exit->errors)).' Modifiez ou annulez la sortie d’abord (onglet Fin de contrat).';

        return false;
    }

    public function create(Dossier $dossier, EmployeeFields $fields, User|string $by): Employee
    {
        $employee = self::hire($dossier, $fields);
        $this->entityManager->persist($employee);
        $this->entityManager->persist($employee->getTerms()[0]);
        $this->auditTrail->inDossier(
            $dossier,
            AuditAction::EmployeeCreated,
            $by,
            \sprintf('Salarié %s %s créé (%s, entrée le %s)', $fields->registrationNumber, $employee->getFullName(), $fields->contractType->label(), FrenchFormat::date($fields->hiredOn)),
            ['dossier' => $dossier->getId(), 'number' => $fields->registrationNumber],
        );

        return $employee;
    }

    /** The employee these fields make, with their first terms, in memory: create() persists them. */
    public static function hire(Dossier $dossier, EmployeeFields $fields): Employee
    {
        $employee = new Employee($dossier, $fields->registrationNumber, $fields->lastName, $fields->firstName, $fields->sex, $fields->birthDate, $fields->contractType, $fields->hiredOn);
        self::write($employee, $fields);
        new EmploymentTerms($employee, $fields->hiredOn, $fields->jobTitle, $fields->classification, $fields->executive, $fields->workingTime, $fields->monthlyHours, $fields->baseSalary, $fields->agreementLevel, $fields->workingTimeModality, $fields->forfaitDays);

        return $employee;
    }

    /** False when nothing changed (nothing is written). */
    public function update(Employee $employee, EmployeeFields $fields, User|string $by): bool
    {
        $before = self::snapshot($employee);
        [$created, $termsNote] = self::apply($employee, $fields);
        if (null !== $created) {
            $this->entityManager->persist($created);
        }
        $changed = array_keys(array_diff_assoc(self::snapshot($employee), $before));
        if ([] === $changed && null === $termsNote) {
            return false;
        }
        $this->auditTrail->inDossier(
            $employee->getDossier(),
            AuditAction::EmployeeChanged,
            $by,
            \sprintf('Salarié %s modifié', $employee->getRegistrationNumber()).(null === $termsNote ? '' : ' : '.$termsNote),
            ['dossier' => $employee->getDossier()->getId(), 'number' => $employee->getRegistrationNumber(), 'fields' => $changed, 'before' => array_intersect_key($before, array_flip($changed)), 'terms' => $fields->termsFrom->format('Y-m-d')],
        );

        return true;
    }

    /**
     * These fields written on the employee in memory: the civil status and the contract, the day of hire moving the first
     * terms, and the terms of that day corrected or a new row started there (to persist: update() does).
     *
     * @return array{0: ?EmploymentTerms, 1: ?string} the terms created, and what happened to the terms, in French
     */
    public static function apply(Employee $employee, EmployeeFields $fields): array
    {
        $first = $employee->getTerms()[0];
        $movedHire = $fields->hiredOn != $employee->getHiredOn();
        self::write($employee, $fields);
        if ($movedHire) {
            $first->startOn($fields->hiredOn);
        }
        $terms = $employee->termsStartingOn($fields->termsFrom);
        if (null === $terms) {
            $created = new EmploymentTerms($employee, $fields->termsFrom, $fields->jobTitle, $fields->classification, $fields->executive, $fields->workingTime, $fields->monthlyHours, $fields->baseSalary, $fields->agreementLevel, $fields->workingTimeModality, $fields->forfaitDays);

            return [$created, \sprintf('nouvelles conditions à compter du %s', FrenchFormat::date($fields->termsFrom))];
        }
        if (self::termsDiffer($terms, $fields)) {
            $terms->describe($fields->jobTitle, $fields->classification, $fields->executive, $fields->workingTime, $fields->monthlyHours, $fields->baseSalary, $fields->agreementLevel, $fields->workingTimeModality, $fields->forfaitDays);

            return [null, \sprintf('conditions du %s corrigées', FrenchFormat::date($fields->termsFrom))];
        }

        return [null, null];
    }

    /** Why these terms may not be deleted, or null when they may: the first ones start the contract, and a validated payslip keeps those it read (step 4.4c). */
    public function termsDeletionRefusal(EmploymentTerms $terms): ?string
    {
        if ($terms === $terms->getEmployee()->getTerms()[0]) {
            return 'Les conditions de l’embauche ne se suppriment pas : corrigez-les.';
        }

        return ValidatedPayslipLocks::termsDeletion($terms, $this->payslips->findValidatedMonths($terms->getEmployee()));
    }

    /** Why the employee may not be deleted, or null when they may: once a payslip of theirs is validated (step 4.4c), or an accepted DSN declares them - its payslip cancelled since (lot 13). */
    public function deletionRefusal(Employee $employee): ?string
    {
        $refusal = ValidatedPayslipLocks::employeeDeletion($this->payslips->findValidatedMonths($employee));
        if (null !== $refusal) {
            return $refusal;
        }
        $filing = $this->socialFilings->acceptedNumberNaming($employee->getDossier(), $employee->getRegistrationNumber());

        return null === $filing ? null : \sprintf('Ce salarié est déclaré dans la %s : il ne se supprime pas. Enregistrez plutôt sa sortie.', $filing);
    }

    public function deleteTerms(EmploymentTerms $terms, User|string $by): void
    {
        if (null !== $this->termsDeletionRefusal($terms)) {
            throw new \LogicException('These terms stay.');
        }
        $employee = $terms->getEmployee();
        $employee->removeTerms($terms);
        $this->entityManager->remove($terms);
        $this->auditTrail->inDossier(
            $employee->getDossier(),
            AuditAction::EmployeeChanged,
            $by,
            \sprintf('Salarié %s : conditions du %s supprimées', $employee->getRegistrationNumber(), FrenchFormat::date($terms->getEffectiveFrom())),
            ['dossier' => $employee->getDossier()->getId(), 'number' => $employee->getRegistrationNumber(), 'terms' => $terms->getEffectiveFrom()->format('Y-m-d'), 'deleted' => true],
        );
    }

    public function delete(Employee $employee, User|string $by): void
    {
        if (null !== $this->deletionRefusal($employee)) {
            throw new \LogicException('An employee with validated payslips stays.');
        }
        $this->auditTrail->inDossier(
            $employee->getDossier(),
            AuditAction::EmployeeDeleted,
            $by,
            \sprintf('Salarié %s %s supprimé', $employee->getRegistrationNumber(), $employee->getFullName()),
            ['dossier' => $employee->getDossier()->getId(), 'number' => $employee->getRegistrationNumber()],
        );
        $this->entityManager->remove($employee);
    }

    private static function write(Employee $employee, EmployeeFields $fields): void
    {
        $employee->identify($fields->registrationNumber, $fields->lastName, $fields->firstName, $fields->sex, $fields->birthDate, $fields->birthPlace, $fields->nationality, $fields->nir);
        $employee->locate($fields->street, $fields->postalCode, $fields->city);
        $employee->withhold($fields->withholdingRate);
        $employee->contract($fields->contractType, $fields->hiredOn, $fields->hireTime, $fields->trialPeriod, $fields->contractEndsOn, $fields->fixedTermReason, $fields->diploma, $fields->trainingCentre, $fields->seasonMonthsBefore, $fields->contractInitialTerm);
    }

    private static function termsDiffer(EmploymentTerms $terms, EmployeeFields $fields): bool
    {
        return $terms->getJobTitle() !== $fields->jobTitle
            || $terms->getClassification() !== $fields->classification
            || $terms->isExecutive() !== $fields->executive
            || $terms->getWorkingTime() !== $fields->workingTime
            || $terms->getMonthlyHours() !== $fields->monthlyHours
            || $terms->getAgreementLevel() !== $fields->agreementLevel
            || $terms->getWorkingTimeModality() !== $fields->workingTimeModality
            || $terms->getForfaitDays() !== $fields->forfaitDays
            || !$terms->getBaseSalary()->equals($fields->baseSalary);
    }

    /** @return array<string, string> the civil status and the contract as text, for comparing two states */
    private static function snapshot(Employee $employee): array
    {
        return [
            'registrationNumber' => $employee->getRegistrationNumber(), 'lastName' => $employee->getLastName(), 'firstName' => $employee->getFirstName(),
            'sex' => $employee->getSex()->value, 'birthDate' => $employee->getBirthDate()->format('Y-m-d'), 'birthPlace' => (string) $employee->getBirthPlace(),
            'nationality' => $employee->getNationality(), 'nir' => (string) $employee->getNir(), 'street' => (string) $employee->getStreet(),
            'postalCode' => (string) $employee->getPostalCode(), 'city' => (string) $employee->getCity(), 'withholdingRate' => (string) $employee->getWithholdingRate(),
            'contractType' => $employee->getContractType()->value, 'hiredOn' => $employee->getHiredOn()->format('Y-m-d'),
            'hireTime' => (string) $employee->getHireTime(), 'trialPeriod' => (string) $employee->getTrialPeriod(),
            'contractEndsOn' => (string) $employee->getContractEndsOn()?->format('Y-m-d'), 'fixedTermReason' => (string) $employee->getFixedTermReason(),
            'diploma' => (string) $employee->getDiploma(), 'trainingCentre' => (string) $employee->getTrainingCentre(),
            'seasonMonthsBefore' => (string) $employee->getSeasonMonthsBefore(), 'contractInitialTerm' => (string) $employee->getContractInitialTerm()?->format('Y-m-d'),
        ];
    }
}
