<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Closing\InventoryWorkState;
use App\Enum\Document\AnomalyNature;
use App\Enum\Document\AnomalyOutcome;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Consultation\Brouillard;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Document\PieceAnomaly;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Document\Processing\PieceProcessing;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxWorkbench;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlements;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The gestures an answer key is played with (conception § 17.3.5, step 10.1), each through the door its screen uses -
 * the same for a student's play: the month's VAT (VatReturns, VatSettlements, VatFilings), the dotations
 * (FixedAssetPostings), the inventory (InventoryWorks), the corporate tax (CorporateTaxReturns), « Valider le
 * brouillard » (Brouillard), the closing (Closings) - named by a word -, and the payroll's - the fiche (EmployeeSheet),
 * « Fin de contrat » (EmployeeExits), the « Éléments du mois » card read by its own rules then « Calculer » and « Valider »
 * (PayslipBook), « Clore le mois » and « Passer l'écriture au brouillard » (PayrollPosting) - written as
 * DemoPayrollMissionFile reads them; and a mission's pièces processed as their answer key says (PieceProcessing). Played
 * by the demonstration's missions and exams; a construction's missions will play them too.
 *
 * @phpstan-import-type PayrollGesture from DemoPayrollMissionFile
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 * @phpstan-import-type PayrollTerms from DemoPayrollMissionFile
 */
final readonly class AnswerGestures
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AssistanceLevels $levels,
        private VatReturns $vatReturns,
        private VatSettlements $vatSettlements,
        private VatFilings $vatFilings,
        private FixedAssetPostings $fixedAssets,
        private InventoryWorks $inventory,
        private CorporateTaxReturns $corporateTax,
        private Brouillard $brouillard,
        private EntryRepository $entries,
        private Closings $closings,
        private EmployeeSheet $employees,
        private EmployeeRepository $employeeRepository,
        private EmployeeExits $exits,
        private PayslipBook $book,
        private PayrollPosting $posting,
        private PayrollStatementsReader $statements,
        private SickPayProposals $sickPay,
        private PiecePreparation $preparation,
        private PieceProcessing $processing,
    ) {
    }

    /**
     * The gestures in their order, inside the dossier's context, each flushed; a refusal of a door is thrown with
     * `$origin` (the file they come from), the gesture and what the screen would have said.
     *
     * @param list<string|PayrollGesture> $gestures
     */
    public function play(Dossier $dossier, array $gestures, User $actor, \DateTimeImmutable $now, string $origin): void
    {
        $assistance = Assistance::at($this->levels->for($dossier));
        foreach ($gestures as $gesture) {
            if (\is_array($gesture)) {
                match ($gesture['kind']) {
                    'hire' => $this->hire($dossier, $gesture['drafts'], $assistance, $actor, $origin),
                    'terms' => $this->terms($dossier, $gesture, $actor, $origin),
                    'exit' => $this->leave($dossier, $gesture['number'], $gesture['draft'], $actor, $origin),
                    'payroll_month' => $this->month($dossier, $gesture, $assistance, $actor, $origin),
                };
            } else {
                match ($gesture) {
                    'vat' => $this->vat($dossier, $actor, $origin),
                    'dotations' => $this->fail($origin, 'dotations', $this->fixedAssets->postDotations($dossier, $actor)->errors),
                    'inventory' => $this->inventory($dossier, $actor, $origin),
                    'corporate_tax' => $this->corporateTax($dossier, $actor, $origin),
                    'validate' => $this->validate($dossier, $actor, $origin),
                    'close' => $this->close($dossier, $actor, $now),
                    default => throw new \InvalidArgumentException($origin.' : geste inconnu : '.$gesture),
                };
            }
            $this->entityManager->flush();
        }
    }

    /**
     * A mission's pièces in their order of arrival, processed as their answer key says: a second arrival set aside, every
     * other posted with its right entry.
     *
     * @param list<Document> $pieces
     */
    public function processPieces(array $pieces, User $actor): void
    {
        foreach ($pieces as $document) {
            if (null !== $document->getDuplicateOf()) {
                $this->setAside($document, $actor);
            } else {
                $this->post($document, $this->preparation->answerKey($document)->proposal, $actor);
            }
        }
    }

    /** A doublon set aside: « Même facture que celle arrivée la veille », rejected. */
    public function setAside(Document $document, User $actor): void
    {
        $this->processing->reportAnomaly($document, new PieceAnomaly(AnomalyNature::Duplicate, 'Même facture que celle arrivée la veille.', AnomalyOutcome::Reject, $document->getDossier()->getDossierDate()), $actor);
        $this->entityManager->flush();
    }

    /** A pièce posted with that entry, as « Enregistrer » does; one that does not post is a fault. */
    public function post(Document $document, ?PieceProposal $entry, User $actor): void
    {
        $check = null === $entry ? null : $this->processing->post($document, $entry, $actor);
        if (null === $check || !$check->posted) {
            throw new \LogicException(\sprintf('La pièce %s ne s’enregistre pas : %s', (string) $document->getNumber(), implode(' ', $check->errors ?? ['aucune écriture proposée.'])));
        }
    }

    /** The month of the dossier's date: its return prepared, its liquidation passed, then - once the month is over - filed and paid on the portal. */
    private function vat(Dossier $dossier, User $actor, string $origin): void
    {
        $period = $this->vatReturns->period($dossier, $dossier->getDossierDate()->modify('first day of this month')) ?? throw new \LogicException('The month is a period of VAT.');
        $bench = $this->vatReturns->workbench($dossier, $period);
        $this->fail($origin, 'vat', $this->vatReturns->record($dossier, $bench, $bench->computation->values, true, false, $actor));
        $bench = $this->vatReturns->workbench($dossier, $period);
        $liquidation = ($this->vatSettlements->liquidation($dossier, $bench) ?? throw new \LogicException('The prepared return proposes its liquidation.'))->entry ?? throw new \LogicException('The prepared return proposes its liquidation.');
        $check = $this->vatSettlements->record($dossier, $liquidation, $actor);
        $this->fail($origin, 'vat', $check->posted ? [] : $check->errors);
        $this->entityManager->flush();
        // The portal takes a return once its period is over: December's, in January.
        if ($dossier->getDossierDate() <= $period->end) {
            return;
        }
        $filing = $this->vatFilings->file($dossier, $bench, $actor);
        if (\is_array($filing)) {
            $this->fail($origin, 'vat', array_map(static fn (PortalFault $fault): string => $fault->motive, $filing));
        } else {
            $this->vatFilings->pay($dossier, $filing, $bench, $actor);
        }
    }

    /** Every cycle of the inventory with something to pass, through its assistant (the dotations apart). */
    private function inventory(Dossier $dossier, User $actor, string $origin): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to inventory.');
        $calculates = Assistance::at($this->levels->for($dossier))->calculatesInventory(false);
        foreach ($this->inventory->board($dossier, $exercise, $calculates) as $row) {
            $kind = null === $row->kind ? null : InventoryWorkKind::tryFrom($row->kind);
            if (InventoryWorkState::ToPost === $row->state && null !== $kind && InventoryWorkKind::Reversals !== $kind) {
                $this->fail($origin, 'inventory '.$kind->value, $this->inventory->post($dossier, $exercise, $kind, $actor)->errors);
            }
        }
    }

    private function corporateTax(Dossier $dossier, User $actor, string $origin): void
    {
        $exercise = $this->corporateTax->exercise($dossier) ?? throw new \LogicException('An exercise for the corporate tax.');
        $prefill = Assistance::at($this->levels->for($dossier))->prefillsTaxResult();
        $bench = $this->typeTaxResult($dossier, $exercise, $prefill, $actor, $origin);
        $proposal = $this->corporateTax->taxProposal($dossier, $bench) ?? throw new \LogicException('The tax of the exercise is proposed.');
        $this->fail($origin, 'corporate_tax', $this->corporateTax->post($dossier, $proposal, $actor)->errors);
        $this->entityManager->flush();
        // As a next request would: the books changed under the memoised workbench.
        $this->corporateTax->reset();
        // The tax passed, the profit (WA) and the tax reintegrated (I7) are typed again.
        $this->typeTaxResult($dossier, $exercise, $prefill, $actor, $origin);
    }

    /**
     * The 2058-A as the student reads it in the books: where the level leaves it to them, they type each
     * line the books give (review 3.9: the tax was posted beside an empty 2058-A, XN at 0).
     */
    private function typeTaxResult(Dossier $dossier, Exercise $exercise, bool $prefill, User $actor, string $origin): CorporateTaxWorkbench
    {
        $bench = $this->corporateTax->workbench($dossier, $exercise, $prefill) ?? throw new \LogicException('The corporate tax reads the statements.');
        if ($prefill) {
            return $bench;
        }
        $amounts = [];
        foreach ($bench->books as $code => $book) {
            $amounts[$code] = (string) $book->euros();
        }
        $this->fail($origin, 'corporate_tax', $this->corporateTax->save($dossier, $bench, $amounts, [], [], $actor));
        $this->entityManager->flush();
        $this->corporateTax->reset();

        return $this->corporateTax->workbench($dossier, $exercise, false) ?? throw new \LogicException('The corporate tax reads the statements.');
    }

    /** « Valider le brouillard », every draft ticked, through the screen's door; one held back is a fault. */
    private function validate(Dossier $dossier, User $actor, string $origin): void
    {
        $outcome = $this->brouillard->validate($dossier, array_map(static fn ($entry): int => (int) $entry->getId(), $this->entries->findDrafts()), $actor);
        $this->fail($origin, 'validate', array_values(array_filter([$outcome->fault, $outcome->held > 0 ? $outcome->held.' écriture(s) retenue(s) au brouillard.' : null])));
    }

    private function close(Dossier $dossier, User $actor, \DateTimeImmutable $now): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to close.');
        $this->closings->closeExercise($dossier, $exercise, $actor, Assistance::at($this->levels->for($dossier)), $now);
    }

    /** @param array<array-key, string> $errors */
    private function fail(string $origin, string $gesture, array $errors): void
    {
        if ([] !== $errors) {
            throw new \InvalidArgumentException($origin.' : '.$gesture.' : '.implode(' ', $errors));
        }
    }

    /**
     * « Nouveau salarié », then each later terms on the fiche, as EmployeeController checks them at the mission's level.
     *
     * @param list<EmployeeDraft> $drafts
     */
    private function hire(Dossier $dossier, array $drafts, Assistance $assistance, User $actor, string $origin): void
    {
        $employee = null;
        foreach ($drafts as $typed) {
            $draft = clone $typed;
            $fields = $this->employees->check($draft, $dossier, $employee, null === $employee && $assistance->requiresHiringDeclarationFields(), $assistance->refusesAgreementFaults())
                ?? throw $this->refused($origin, 'hire '.$draft->registrationNumber, $draft->errors);
            if (null === $employee) {
                $employee = $this->employees->create($dossier, $fields, $actor);
            } else {
                $this->employees->update($employee, $fields, $actor);
            }
            $this->entityManager->flush();
        }
    }

    /**
     * A later row of the conditions, as the fiche saves it: the row in force on the day, its salary (and level) changed.
     *
     * @param PayrollTerms $row
     */
    private function terms(Dossier $dossier, array $row, User $actor, string $origin): void
    {
        $employee = $this->employeeRepository->findOneByNumber($dossier, $row['number']) ?? throw $this->refused($origin, 'terms '.$row['number'], ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = EmployeeDraft::of($employee, $employee->termsAt($row['from']));
        $draft->termsFrom = $row['from']->format('Y-m-d');
        $draft->baseSalary = $row['salary']->cents;
        $draft->agreementLevel = $row['level'] ?? $draft->agreementLevel;
        $fields = $this->employees->check($draft, $dossier, $employee)
            ?? throw $this->refused($origin, 'terms '.$row['number'], $draft->errors);
        $this->employees->update($employee, $fields, $actor);
    }

    /** « Fin de contrat », saved (F10). */
    private function leave(Dossier $dossier, string $number, ExitDraft $typed, User $actor, string $origin): void
    {
        $employee = $this->employeeRepository->findOneByNumber($dossier, $number) ?? throw $this->refused($origin, 'exit '.$number, ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = clone $typed;
        $fields = $this->exits->check($draft, $employee) ?? throw $this->refused($origin, 'exit '.$number, $draft->errors);
        $refusal = $this->exits->refusal($employee, $fields);
        if (null !== $refusal) {
            throw $this->refused($origin, 'exit '.$number, ['exitOn' => $refusal]);
        }
        $this->exits->record($employee, $fields, $actor);
    }

    /**
     * The month of pay open: each payslip's card read by its rules, calculated and validated at the mission's level, the
     * month closed, then its entry passed to the brouillard - by the closing itself under « Comptabiliser ».
     *
     * @param PayrollMonth $gesture
     */
    private function month(Dossier $dossier, array $gesture, Assistance $assistance, User $actor, string $origin): void
    {
        $month = $this->book->month($dossier);
        $where = 'payroll_month '.$gesture['month']->format('Y-m');
        if ($month != $gesture['month']) {
            throw $this->refused($origin, $where, ['month' => 'Le mois de paie ouvert est '.$month->format('Y-m').'.']);
        }
        $plan = $this->book->plan($dossier);
        $employees = $this->book->employeesOf($dossier, $month);
        $paid = array_map(static fn ($employee): string => $employee->getRegistrationNumber(), $employees);
        $strangers = array_diff(array_keys($gesture['typed'] + $gesture['removed']), $paid);
        if ([] !== $strangers) {
            throw $this->refused($origin, $where, ['elements' => 'Ce mois ne paie pas '.implode(', ', $strangers).'.']);
        }
        foreach ($employees as $employee) {
            $number = $employee->getRegistrationNumber();
            $last = PayslipBook::lastEntries($employee, $month, $plan);
            $fields = PayslipElementFields::of($plan, $last);
            $typed = $gesture['typed'][$number] ?? [];
            $offered = array_map(static fn ($field): string => $field->key(), $fields);
            foreach (array_keys($typed) as $key) {
                if (1 === preg_match('/^(quantity|amount|rate)\./', $key) && !\in_array($key, $offered, true)) {
                    throw $this->refused($origin, $where.' '.$number, [$key => 'La carte « Éléments du mois » n’a pas ce champ.']);
                }
            }
            $read = PayslipElementsRules::read($fields, PayslipElementFields::takesPaidLeave($plan), $typed, $last);
            if (null === $read['elements']) {
                throw $this->refused($origin, $where.' '.$number, $read['errors']);
            }
            $elements = $read['elements'];
            if (\in_array($number, $gesture['propose'], true)) {
                $elements = $this->proposed($employee, $month, $elements, $plan, $origin, $where.' '.$number);
            }
            $calculation = $this->book->calculate($employee, $month, $elements, $plan, new PayslipAdjustments($gesture['removed'][$number] ?? []));
            if (null !== $calculation['refusal']) {
                throw $this->refused($origin, $where.' '.$number, ['calculation' => $calculation['refusal']]);
            }
            $payslip = $this->book->record($employee, $month, $elements, new PayslipAdjustments($gesture['removed'][$number] ?? []));
            $this->entityManager->flush();
            $refusal = $this->book->validate($payslip, $actor, $assistance);
            if (null !== $refusal) {
                throw $this->refused($origin, $where.' '.$number, ['validation' => $refusal]);
            }
            $this->entityManager->flush();
        }
        $refusal = $this->book->close($dossier, $actor);
        if (null !== $refusal) {
            throw $this->refused($origin, $where, ['close' => $refusal]);
        }
        $this->entityManager->flush();
        $statements = $this->statements->of($dossier, $month);
        $this->posting->monthClosed($dossier, $statements, $actor);
        if ($gesture['post'] && [] === $this->posting->standing($dossier, PayrollEntries::monthDocument($month))) {
            $check = $this->posting->post($dossier, $statements, $actor);
            if (!$check->isWritable()) {
                throw $this->refused($origin, $where, $check->errors);
            }
        }
    }

    /**
     * « Proposer le maintien » of the « Absences » card, as PayslipsController answers it: the hours of the sick pay
     * rubriques filled from the arrest the card carries, what was typed beside them (the IJSS) kept.
     *
     * @param list<PayrollItemSpec> $plan
     */
    private function proposed(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, string $origin, string $where): PayslipElements
    {
        if (null === $elements->sickLeave) {
            throw $this->refused($origin, $where, ['sickLeave' => 'Le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.']);
        }
        try {
            $proposal = $this->sickPay->propose($employee, $month, $elements->sickLeave);
        } catch (\LogicException $error) {
            throw $this->refused($origin, $where, ['sickLeave' => $error->getMessage()]);
        }
        $filled = SickPayProposals::hoursByCode($proposal['month'], $plan);
        if ([] !== $filled['missing']) {
            throw $this->refused($origin, $where, ['sickLeave' => 'Le plan de paie n’a pas de rubrique pour une période du maintien.']);
        }

        return $elements->withSickPayHours($filled['codes'], $filled['hours']);
    }

    /** @param array<array-key, string> $errors */
    private function refused(string $origin, string $gesture, array $errors): \InvalidArgumentException
    {
        $said = [];
        foreach ($errors as $field => $error) {
            $said[] = $field.' : '.$error;
        }

        return new \InvalidArgumentException($origin.' : '.$gesture.' : '.implode(' ; ', $said));
    }
}
