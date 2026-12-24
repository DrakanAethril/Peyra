<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\PayrollBody;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\PayrollBodyKind;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Exit\ExitRules;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Payslip\ValidatedPayslipLocks;
use App\Service\Payroll\Plan\PayrollItemDraft;
use App\Service\Payroll\Plan\PayrollItemRules;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Payroll\Settings\PayrollEstablishmentDraft;
use App\Service\Payroll\Settings\PayrollEstablishmentRules;
use App\Service\Payroll\Statement\PayrollChart;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollMonthPayslip;
use App\Service\Payroll\Statement\PayrollMonthStatements;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Family 6 of the validator, the payroll (conception § 17.4.2), played by Peyra's own payroll in memory - never
 * persisted - as the installation will play it through its doors: the establishment (PayrollEstablishmentRules), the
 * standard plan de paie with the conventional rubriques of the dossier's agreement (PayrollPlanInstaller::standardFor()),
 * each employee hired and each later terms as the fiche checks them (EmployeeSheet::checkOf(), the agreement's trial
 * period included), each exit as the « Fin de contrat » tab does (ExitRules, ValidatedPayslipLocks), then every month of
 * pay as AnswerGestures plays one: a card only for an employee the month pays, on the fields the card offers
 * (PayslipElementsRules), the maintien proposed (SickPayProposals::proposeOf()), the payslip calculated by the engine
 * (PayslipBook::compute()) on the year to date of the payslips before it, and refused when the « Contrôles » card would
 * stop its validation at level B (PayslipBook::controlsOf()) - unless the card declares the gap a mission wants found
 * (`intended_fault`), which must then be one.
 *
 * The chunks accepted are played again first, for the employees, the year to date and the arrests they leave; what the
 * opening's last month of pay credits to 431, 437 and 4421 is the opening's social debts, which family 5 derives. The
 * net of each payslip is kept for the `{{net:…}}` markers. The maximum working durations (48 hours a week, 10 a day) are
 * not checked: Peyra has neither their values nor a calculation of them (A-VERIFIER, QUESTIONS).
 */
final class BuildPayrollRules
{
    /** The draft's fields, as the employee's node names them (DemoEmployeeFile): the civil status and the contract. */
    private const array EMPLOYEE_FIELDS = [
        'registrationNumber' => 'number', 'lastName' => 'last_name', 'firstName' => 'first_name', 'sex' => 'sex',
        'birthDate' => 'birth_date', 'birthPlace' => 'birth_place', 'nationality' => 'nationality', 'nir' => 'nir',
        'street' => 'street', 'postalCode' => 'postal_code', 'city' => 'city', 'withholdingRate' => 'withholding_rate',
        'contractType' => 'contract.type', 'hiredOn' => 'contract.hired_on', 'hireTime' => 'contract.hire_time',
        'trialPeriod' => 'contract.trial', 'contractEndsOn' => 'contract.ends_on', 'contractInitialTerm' => 'contract.initial_term', 'fixedTermReason' => 'contract.reason',
        'seasonal' => 'contract.seasonal', 'seasonMonthsBefore' => 'contract.season_months_before', 'diploma' => 'contract.diploma', 'trainingCentre' => 'contract.training_centre',
    ];

    /** The draft's fields of a row of terms. */
    private const array TERMS_FIELDS = [
        'termsFrom' => 'from', 'jobTitle' => 'job', 'classification' => 'classification', 'status' => 'status',
        'workingTime' => 'time', 'monthlyHours' => 'hours', 'agreementLevel' => 'level', 'workingTimeModality' => 'modality', 'forfaitDays' => 'forfait_days', 'baseSalary' => 'salary',
    ];

    /** The exit draft's fields. */
    private const array EXIT_FIELDS = [
        'reason' => 'reason', 'notifiedOn' => 'notified_on', 'exitOn' => 'exit_on', 'ground' => 'ground', 'noticeWaivedFrom' => 'notice_waived_from',
    ];

    /** The roots of the social debts the opening derives (ComputedByPeyra::OPENING_ROOTS), the net to pay (421) apart. */
    private const array DEBT_ROOTS = ['431', '437', '4421'];

    private bool $current = false;
    private ?Dossier $dossier = null;
    private ?\DateTimeImmutable $openStart = null;
    private ?CollectiveAgreement $agreement = null;
    private ?PayslipEstablishment $establishment = null;
    private string $collectiveHours = '';
    /** @var list<PayrollItemSpec> */
    private array $plan = [];
    /** @var list<PayrollBody> */
    private array $bodies = [];
    /** @var array<array-key, Employee> by registration number */
    private array $employees = [];
    /** @var array<array-key, list<array{month: \DateTimeImmutable, figures: array<string, int>, charged: ?array<array-key, BigDecimal>}>> each employee's payslips, figures of the month and bases charged */
    private array $validated = [];
    /** @var array<array-key, list<array{month: \DateTimeImmutable, leave: SickLeave}>> */
    private array $arrests = [];
    /** @var list<array{account: string, label: string, credit: Money}> */
    private array $openingDebts = [];
    /** @var list<array{path: string, month: string, number: string, name: string, gross: Money, netPay: Money}> */
    private array $payslips = [];
    /** @var array<array-key, Money> */
    private array $nets = [];

    private function __construct(private readonly BuildReferences $references)
    {
    }

    /** The payroll of the construction played up to this chunk, with the chunk's first fault of family 6, if any. */
    public static function check(BuildDocument $document, BuildReferences $references): BuildPayroll
    {
        $rules = new self($references);
        if (null !== $references->base) {
            try {
                $rules->prolong($references->base);
            } catch (BuildFault) {
                // Checked whole when the construction was created (prolongation()): what it leaves is read up to there.
            }
        }
        foreach ($references->accepted as $accepted) {
            try {
                $rules->play($accepted->chunk);
            } catch (BuildFault) {
                // Accepted under these rules: what it leaves is read up to there.
            }
        }
        $rules->current = true;
        $fault = null;
        try {
            $rules->play($document->chunk);
        } catch (BuildFault $refused) {
            $fault = $refused;
        }

        return new BuildPayroll($fault, $rules->openingDebts, $rules->payslips, $rules->nets);
    }

    /**
     * The payroll of the copy a prolonged construction starts from: its settings and own rubriques, its employees as
     * their fiches would take them, their exits, and the figures of the payslips validated (the year to date).
     *
     * @throws BuildFault at the first fiche that refuses (the copy cannot be prolonged)
     */
    public static function prolongation(BuildBase $base, BuildReferences $references): void
    {
        (new self($references))->prolong($base);
    }

    private function prolong(BuildBase $base): void
    {
        $this->play($base->company->chunk);
        $dossier = $this->dossier ?? throw new \LogicException('A base has its company.');
        if (null === $base->payroll) {
            return;
        }
        $this->settings($base->payroll['establishment'], $base->payroll['bodies'], $base->payroll['items'], $dossier);
        foreach ($base->employees as $i => $drafts) {
            $this->hire($drafts, 'employees['.$i.']', $dossier);
        }
        foreach ($base->exits as $i => $exit) {
            $this->leave($exit['number'], $exit['draft'], 'exits['.$i.']');
        }
        $this->validated = $base->payslips;
    }

    private function play(object $chunk): void
    {
        if ($chunk instanceof CompanyChunk) {
            $this->dossier = new Dossier(DossierKind::Template, $chunk->company->company, $chunk->company->dossierDate, null, null, $chunk->company->dossierDate, null);
            foreach ($chunk->company->exercises as $exercise) {
                if (!$exercise['closed']) {
                    $this->openStart = $exercise['start'];
                }
            }
        } elseif ($chunk instanceof OpeningChunk && null !== $chunk->payroll && null !== $this->dossier) {
            $this->opening($chunk, $this->dossier);
        } elseif ($chunk instanceof PayrollChunk && null !== $this->dossier && null !== $this->establishment) {
            $this->payroll($chunk, $this->dossier);
        }
    }

    private function opening(OpeningChunk $chunk, Dossier $dossier): void
    {
        $file = $chunk->payroll ?? throw new \LogicException('A payroll.');
        $this->settings($file->establishment, $file->bodies, $file->items, $dossier);

        foreach ($chunk->employees->employees as $i => $drafts) {
            $this->hire($drafts, 'employees['.$i.']', $dossier);
        }
        $last = null;
        foreach ($chunk->payrollMonths as $i => $month) {
            $statements = $this->month($month, 'payroll_months['.$i.']', $chunk->intendedFaults);
            if (null === $last || $statements->month > $last->month) {
                $last = $statements;
            }
        }
        if (null !== $last && null !== $this->openStart && $last->month < $this->openStart) {
            $this->debts($last);
        }
    }

    /**
     * The establishment, the bodies, the standard plan and the dossier's own rubriques, each checked as its screen would.
     *
     * @param list<array{kind: PayrollBodyKind, name: string, reference: string, account: ?string}> $bodies
     * @param list<array{draft: PayrollItemDraft, body: ?PayrollBodyKind}>                          $items
     */
    private function settings(PayrollEstablishmentDraft $draft, array $bodies, array $items, Dossier $dossier): void
    {
        $fields = PayrollEstablishmentRules::check($draft, array_map('strval', array_keys($this->references->collectiveAgreements)));
        if (null === $fields) {
            $field = (string) array_key_first($draft->errors);
            $this->fault(BuildRefusalCode::PayrollSettings, 'agreement' === $field ? 'payroll.agreement' : 'payroll.establishment.'.self::snake($field), $draft->errors[$field] ?? 'Les paramètres de paie sont refusés.', 'Corrige l’établissement comme l’écran des paramètres de paie le demanderait.');
        }
        $this->agreement = null === $fields->agreementIdcc ? null : ($this->references->collectiveAgreements[$fields->agreementIdcc] ?? throw new \LogicException('The agreement '.$fields->agreementIdcc.' of the references.'));
        $this->establishment = new PayslipEstablishment($fields->headcount, $fields->workAccidentRate, $fields->mobilityRate, $fields->monthlyHours);
        $this->collectiveHours = $fields->monthlyHours;

        $standard = $this->references->payrollPlan ?? throw new \LogicException('The standard plan de paie in the references.');
        foreach ($bodies as $body) {
            $this->bodies[] = new PayrollBody($dossier, $body['kind'], $body['name'], $body['reference'], $body['account']);
        }
        foreach (PayrollPlanInstaller::standardFor($standard['items'], $this->agreement, $this->references->regulatoryAt, $dossier->getDossierDate(), $items) as $item) {
            $body = null;
            if (null !== $item['body']) {
                foreach ($this->bodies as $candidate) {
                    if ($candidate->getKind() === $item['body']) {
                        $body = $candidate;
                        break;
                    }
                }
                if (null === $body) {
                    $body = new PayrollBody($dossier, $item['body'], $standard['bodies'][$item['body']->value] ?? $item['body']->label(), '');
                    $this->bodies[] = $body;
                }
            }
            $this->plan[] = PayrollItemRules::check($item['draft'], $body) ?? throw new \LogicException('The standard rubrique '.$item['draft']->code.' passes its rules.');
        }
        // The dossier's own rubriques, each checked as its fiche would check it, beside the standard plan.
        $codes = array_map(static fn (PayrollItemSpec $spec): string => $spec->code, $this->plan);
        foreach ($items as $i => $item) {
            $at = 'payroll.items['.$i.']';
            $draft = clone $item['draft'];
            $body = null;
            if (null !== $item['body']) {
                foreach ($this->bodies as $candidate) {
                    if ($candidate->getKind() === $item['body']) {
                        $body = $candidate;
                        break;
                    }
                }
                if (null === $body) {
                    $this->fault(BuildRefusalCode::PayrollSettings, $at.'.body', \sprintf('Le dossier n’a aucun organisme « %s ».', $item['body']->label()), 'Déclare cet organisme dans `payroll.bodies`.');
                }
            }
            if (\in_array($draft->code, $codes, true)) {
                $this->fault(BuildRefusalCode::PayrollSettings, $at.'.code', \sprintf('La rubrique %s est déjà au plan de paie.', $draft->code), 'Donne un code libre : le plan standard et la convention en occupent déjà.');
            }
            $spec = PayrollItemRules::check($draft, $body);
            if (null === $spec) {
                $field = (string) array_key_first($draft->errors);
                $this->fault(BuildRefusalCode::PayrollSettings, $at.'.'.('sortOrder' === $field ? 'order' : (string) preg_replace('/^(employee|employer)_/', '$1.', self::snake($field))), $draft->errors[$field] ?? 'La rubrique est refusée.', 'Corrige la rubrique comme sa fiche le demanderait.');
            }
            $codes[] = $spec->code;
            $this->plan[] = $spec;
        }
    }

    private function payroll(PayrollChunk $chunk, Dossier $dossier): void
    {
        foreach ($chunk->hires as $i => $hire) {
            $this->hire($hire['drafts'], 'hires['.$i.']', $dossier);
        }
        foreach ($chunk->terms as $i => $row) {
            $at = 'terms['.$i.']';
            $employee = $this->employee($row['number']);
            $draft = EmployeeDraft::of($employee, $employee->termsAt($row['from']));
            $draft->termsFrom = $row['from']->format('Y-m-d');
            $draft->baseSalary = $row['salary']->cents;
            $draft->agreementLevel = $row['level'] ?? $draft->agreementLevel;
            $fields = EmployeeSheet::checkOf($draft, $employee, $this->collectiveHours, $this->agreement, $this->references->regulatoryAt, static fn (): ?string => null);
            if (null === $fields) {
                $field = (string) array_key_first($draft->errors);
                $this->fault(BuildRefusalCode::PayrollEmployee, $at.(\in_array($field, ['termsFrom', 'baseSalary', 'agreementLevel'], true) ? '.'.self::TERMS_FIELDS[$field] : ''), $draft->errors[$field] ?? 'Ces conditions sont refusées.', 'Corrige les conditions comme la fiche du salarié le demanderait (date, salaire, niveau).');
            }
            EmployeeSheet::apply($employee, $fields);
        }
        foreach ($chunk->exits as $i => $row) {
            $this->leave($row['number'], $row['draft'], 'exits['.$i.']');
        }
        foreach ($chunk->months as $i => $month) {
            $this->month($month, 'months['.$i.']', $chunk->intendedFaults);
        }
    }

    /** An employee's exit, as the tab « Fin de contrat » checks it, after the months of pay already done. */
    private function leave(string $number, ExitDraft $typed, string $at): void
    {
        $employee = $this->employee($number);
        $draft = clone $typed;
        $terms = $employee->getTerms();
        $latest = $terms[array_key_last($terms) ?? throw new \LogicException('An employee has terms.')];
        $fields = ExitRules::check($draft, $employee->getContractType(), $employee->getHiredOn(), $employee->getContractEndsOn(), $latest->getEffectiveFrom());
        if (null === $fields) {
            $field = (string) array_key_first($draft->errors);
            $this->fault(BuildRefusalCode::PayrollExit, $at.(isset(self::EXIT_FIELDS[$field]) ? '.'.self::EXIT_FIELDS[$field] : ''), $draft->errors[$field] ?? 'Cette sortie est refusée.', 'Corrige la sortie comme l’onglet « Fin de contrat » le demanderait.');
        }
        $locked = ValidatedPayslipLocks::exitChange($employee->getExitOn(), $fields->exitOn, array_map(static fn (array $payslip): \DateTimeImmutable => $payslip['month'], $this->validated[$number] ?? []));
        if (null !== $locked) {
            $this->fault(BuildRefusalCode::PayrollExit, $at.'.exit_on', $locked, 'Une sortie suit les mois de paie déjà faits : date-la après le dernier bulletin du salarié.');
        }
        $employee->leave($fields->reason, $fields->notifiedOn, $fields->exitOn, $fields->ground, $fields->noticeWaivedFrom, $fields->pensionEntitled);
    }

    /**
     * An employee hired, then each later terms, as the fiche checks them (the agreement's trial period refused).
     *
     * @param list<EmployeeDraft> $drafts the hire first
     */
    private function hire(array $drafts, string $at, Dossier $dossier): void
    {
        $employee = null;
        foreach ($drafts as $j => $typed) {
            $draft = clone $typed;
            $fields = EmployeeSheet::checkOf($draft, $employee, $this->collectiveHours, $this->agreement, $this->references->regulatoryAt, static fn (): ?string => null);
            if (null === $fields) {
                $field = (string) array_key_first($draft->errors);
                $path = match (true) {
                    isset(self::TERMS_FIELDS[$field]) => $at.'.terms['.$j.'].'.self::TERMS_FIELDS[$field],
                    isset(self::EMPLOYEE_FIELDS[$field]) => $at.'.'.self::EMPLOYEE_FIELDS[$field],
                    default => $at,
                };
                $this->fault(BuildRefusalCode::PayrollEmployee, $path, $draft->errors[$field] ?? 'Ce salarié est refusé.', 'Corrige le salarié comme sa fiche le demanderait ; une période d’essai ne dépasse pas celle de la convention.');
            }
            if (null === $employee) {
                $employee = EmployeeSheet::hire($dossier, $fields);
            } else {
                EmployeeSheet::apply($employee, $fields);
            }
        }
        if (null !== $employee) {
            $this->employees[$employee->getRegistrationNumber()] = $employee;
        }
    }

    /**
     * A month of pay, as AnswerGestures plays one: each payslip of the month calculated and checked, then kept as validated.
     *
     * @param array{kind: 'payroll_month', month: \DateTimeImmutable, typed: array<string, array<string, string>>, removed: array<string, list<string>>, propose: list<string>, post: bool} $gesture
     * @param array<string, array<string, string>>                                                                                                                                      $intended by month, the mission each employee's card leaves wrong
     */
    private function month(array $gesture, string $at, array $intended): PayrollMonthStatements
    {
        $month = $gesture['month'];
        $key = $month->format('Y-m');
        $paid = array_filter($this->employees, static fn (Employee $employee): bool => PayslipBook::paysIn($employee, $month));
        foreach (array_keys($gesture['typed'] + $gesture['removed']) as $number) {
            if (!isset($paid[$number])) {
                $this->fault(BuildRefusalCode::NotEmployed, $at.'.elements.'.$number, \sprintf('Le mois de paie %s ne paie pas %s : son contrat ne couvre aucun jour du mois.', $key, $number), 'Une carte n’est donnée qu’à un salarié sous contrat ce mois-là : embauché avant sa fin, sorti après son début.');
            }
        }
        $day = PayslipBook::payDay($month);
        $regulatory = ($this->references->regulatoryAt)($day);
        $establishment = $this->establishment ?? throw new \LogicException('An establishment.');
        $statements = [];
        foreach ($paid as $number => $employee) {
            $number = (string) $number;
            $here = $at.'.elements.'.$number;
            $last = PayslipBook::lastEntries($employee, $month, $this->plan, PayslipBook::annualBonusOf($employee, $month, $this->agreement, $this->references->regulatoryAt));
            $fields = PayslipElementFields::of($this->plan, $last);
            $typed = $gesture['typed'][$number] ?? [];
            $offered = array_map(static fn ($field): string => $field->key(), $fields);
            foreach (array_keys($typed) as $field) {
                if (1 === preg_match('/^(quantity|amount|rate)\./', $field) && !\in_array($field, $offered, true)) {
                    $this->fault(BuildRefusalCode::PayrollCard, $here.'.'.$field, \sprintf('La carte « Éléments du mois » de %s n’a pas le champ %s en %s.', $number, $field, $key), 'Une rubrique se saisit dans le champ que sa carte offre : une quantité pour une rubrique en heures, un montant pour une prime fixe, un taux pour un pourcentage ; reference_get, `payroll_items`, le dit.');
                }
            }
            $read = PayslipElementsRules::read($fields, PayslipElementFields::takesPaidLeave($this->plan), $typed, $last, PayslipBook::publicHolidaysOf($employee, $month, $this->agreement, $this->references->regulatoryAt));
            $elements = $read['elements'];
            if (null === $elements) {
                $field = (string) array_key_first($read['errors']);
                $this->fault(BuildRefusalCode::PayrollCard, $here.'.'.self::cardPath($field), $read['errors'][$field] ?? 'La carte est refusée.', 'Corrige la carte comme l’écran « Éléments du mois » le demanderait.');
            }
            if (\in_array($number, $gesture['propose'], true)) {
                $leave = $elements->sickLeave;
                if (null === $leave) {
                    $this->fault(BuildRefusalCode::PayrollCard, $here.'.sick_leave', 'Le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.', 'Donne `sick_leave` (`from`, `to`) sur la carte, ou retire le matricule de `propose`.');
                }
                try {
                    $proposal = SickPayProposals::proposeOf($employee, $this->agreement, $month, $leave, $this->arrests[$number] ?? [], $this->references->regulatoryAt);
                } catch (\LogicException $error) {
                    $this->fault(BuildRefusalCode::PayrollCard, $here.'.sick_leave', $error->getMessage(), 'Corrige l’arrêt ; Peyra ne propose le maintien que sur des valeurs qu’il a.');
                }
                $filled = SickPayProposals::hoursByCode($proposal['month'], $this->plan);
                if ([] !== $filled['missing']) {
                    $this->fault(BuildRefusalCode::PayrollCard, $here.'.sick_leave', 'Le plan de paie n’a pas de rubrique pour une période du maintien.', 'Le maintien se propose sur les rubriques du plan standard : retire le matricule de `propose`.');
                }
                $elements = $elements->withProposedHours($filled['codes'], $filled['hours']);
            }
            $before = [];
            $charged = [];
            foreach ($this->validated[$number] ?? [] as $earlier) {
                if ($earlier['month']->format('Y') === $month->format('Y') && $earlier['month'] < $month) {
                    $before[] = $earlier['figures'];
                    $charged = null === $charged || null === $earlier['charged'] ? null : [...$charged, $earlier['charged']];
                }
            }
            $yearToDate = PayslipSnapshot::yearToDateOf($before, $charged);
            $legalSickPay = SickPayProposals::legalFloor($employee, $this->agreement, $month, $elements->sickLeave, fn (): array => $this->arrests[$number] ?? [], $this->references->regulatoryAt);
            $calculation = PayslipBook::compute($employee, $month, $elements, $this->plan, new PayslipAdjustments($gesture['removed'][$number] ?? []), $establishment, $this->agreement, $regulatory, $yearToDate, $legalSickPay);
            $payslip = $calculation['payslip'];
            if (null === $payslip) {
                $this->fault(BuildRefusalCode::PayrollCalculation, $here, \sprintf('Le bulletin de %s (%s) ne se calcule pas : %s', $number, $key, $calculation['refusal'] ?? ''), 'Corrige la fiche du salarié ou sa carte : le moteur de paie de Peyra dit ce qui lui manque.');
            }
            $refusal = PayslipBook::controlsOf($employee, $month, $elements, $payslip, 0, $this->agreement, $this->references->regulatoryAt)->refusal();
            $wanted = $intended[$key][$number] ?? null;
            if (null !== $refusal && null === $wanted) {
                $this->fault(BuildRefusalCode::PayrollControls, $here, \sprintf('Peyra refuserait de valider le bulletin de %s (%s) au niveau B : %s', $number, $key, $refusal), 'Corrige le salaire ou le niveau du salarié (SMIC, minimum de la convention) ; un écart voulu par une mission se déclare sur la carte (`intended_fault`).');
            }
            if (null === $refusal && null !== $wanted) {
                $this->fault(BuildRefusalCode::PayrollIntendedFault, $here.'.intended_fault', \sprintf('La carte de %s (%s) déclare l’écart que la mission « %s » fait trouver, mais le bulletin passe les contrôles de Peyra.', $number, $key, $wanted), 'Retire `intended_fault`, ou fais l’écart (un salaire sous le minimum, par exemple) dans la fiche du salarié.');
            }
            $frozen = PayslipSnapshot::toArray($payslip, $yearToDate);
            $this->validated[$number][] = ['month' => $month, 'figures' => PayslipSnapshot::monthFigures($frozen), 'charged' => PayslipSnapshot::chargedBases($frozen)];
            if (null !== $elements->sickLeave) {
                $this->arrests[$number][] = ['month' => $month, 'leave' => $elements->sickLeave];
            }
            $this->nets[$number.'|'.$key] = $payslip->totals->netPay;
            $statements[] = new PayrollMonthPayslip($number, $employee->getFullName(), PayslipSnapshot::fromArray($frozen));
            if ($this->current) {
                $this->payslips[] = ['path' => $here, 'month' => $key, 'number' => $number, 'name' => $employee->getFullName(), 'gross' => $payslip->gross, 'netPay' => $payslip->totals->netPay];
            }
        }

        return PayrollMonthStatements::of($month, $statements, PayrollChart::of($this->plan, $this->bodies));
    }

    /** What the month's entry credits to the social bodies and to the withholding tax: the opening's social debts. */
    private function debts(PayrollMonthStatements $statements): void
    {
        $label = 'Paie '.FrenchFormat::ofPeriod($statements->month);
        foreach (PayrollEntries::month($statements, 'OD')->lines as $line) {
            $root = array_filter(self::DEBT_ROOTS, static fn (string $root): bool => str_starts_with($line->account, $root));
            if ([] !== $root && $line->credit > 0) {
                $this->openingDebts[] = ['account' => $line->account, 'label' => $label, 'credit' => Money::cents($line->credit)];
            }
        }
    }

    private function employee(string $number): Employee
    {
        return $this->employees[$number] ?? throw new \LogicException('The employee '.$number.' is a reference already checked.');
    }

    /** A card's field as the format writes it: `paidLeave.daysTaken` is `paid_leave.days_taken`. */
    private static function cardPath(string $field): string
    {
        return implode('.', array_map(self::snake(...), explode('.', $field)));
    }

    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }

    private function fault(BuildRefusalCode $code, string $path, string $message, string $fix): never
    {
        throw new BuildFault($code, $path, $message, $fix);
    }
}
