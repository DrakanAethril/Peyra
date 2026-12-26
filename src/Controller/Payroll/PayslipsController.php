<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\MonthlyPayslip;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\PayslipStatus;
use App\Enum\Payroll\SickLeaveNature;
use App\Enum\Payroll\SickPayOrigin;
use App\Security\Voter\DossierRightVoter;
use App\Security\Voter\DossierVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Agreement\AgreementOvertime;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\SickPayCounters;
use App\Service\Payroll\Agreement\SickPayRight;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipNetGuarantee;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipContractFigures;
use App\Service\Payroll\Payslip\PayslipElementField;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\PayslipLineCells;
use App\Service\Payroll\Payslip\PayslipPrintLines;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Payslip\PayslipView;
use App\Service\Payroll\Payslip\PublicHolidayMonth;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Paie et social › Bulletins (steps 4.4a and 4.4b), à la manière de Sage: the month paid with one
 * payslip per employee and where it stands (gabarit L), « Clore le mois » once every one is validated
 * and, for a teacher, « Rouvrir » the last month closed; then the payslip opened one employee at a time
 * (gabarit X, maquette 4): the employees of the month on the left, the « Éléments du mois » card, the
 * lines - a grid whose base and rate cells are typed in (a value forced is marked), Inser adds a
 * rubrique, Ctrl+Suppr removes one -, each line's explanation on a click or F5, and the figures under
 * them. Saving (F10, F9) calculates at once; « Valider le bulletin » (Ctrl+Entrée) freezes it; a
 * validated payslip is printed (« Aperçu PDF », a duplicata once sent), sent to the employee
 * (simulated) or cancelled while its month is open. Read with PAYROLL_READ, written with PAYROLL_ENTER;
 * reopening a month is a teacher's (DossierVoter::SET_DATE).
 */
#[Route('/d/{dossier}/payroll/payslips', requirements: ['dossier' => '\d+'])]
final class PayslipsController extends AbstractController
{
    use PayrollPdfTrait;

    #[Route('', name: 'app_payroll_payslips', methods: ['GET'])]
    public function index(Dossier $dossier, PayslipBook $book): Response
    {
        $this->readable($dossier);
        $month = $book->month($dossier);
        $employees = $book->employeesOf($dossier, $month);
        $payslips = $book->payslipsOf($dossier, $month);
        $statuses = $this->statuses($employees, $payslips);

        return $this->render('payroll/payslips.html.twig', [
            'dossier' => $dossier,
            'month' => $month,
            'employee_rows' => $employees,
            'statuses' => $statuses,
            'first_to_do' => $this->firstToDo($employees, $statuses),
            'closing_refusals' => $book->closingRefusals($dossier),
            'last_closed' => $book->lastClosed($dossier),
            'can_reopen' => $this->isGranted(DossierVoter::SET_DATE, $dossier) && $this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier),
        ]);
    }

    #[Route('/close', name: 'app_payroll_payslips_close', methods: ['POST'])]
    public function close(Dossier $dossier, Request $request, PayslipBook $book, PayrollPosting $posting, PayrollStatementsReader $statements, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $this->mayEnter($dossier, $request, 'payroll-close-'.$dossier->getId());
        $month = $book->month($dossier);
        $refusal = $book->close($dossier, $me);
        if (null === $refusal) {
            $entityManager->flush();
            $posting->monthClosed($dossier, $statements->of($dossier, $month), $me);
            $this->addFlash('status', \sprintf('Paie %s close : %s s’ouvre.', FrenchFormat::ofPeriod($month), FrenchFormat::period($book->month($dossier))));
        } else {
            $this->addFlash('payslip_fault', $refusal);
        }

        return $this->redirectToRoute('app_payroll_payslips', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/reopen', name: 'app_payroll_payslips_reopen', methods: ['POST'])]
    public function reopen(Dossier $dossier, Request $request, PayslipBook $book, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        if (!$this->isGranted(DossierVoter::SET_DATE, $dossier)) {
            throw new NotFoundHttpException('Reopening a month of pay is a teacher’s.');
        }
        $this->mayEnter($dossier, $request, 'payroll-reopen-'.$dossier->getId());
        $last = $book->lastClosed($dossier);
        $refusal = $book->reopen($dossier, $me);
        if (null === $refusal) {
            $entityManager->flush();
            $this->addFlash('status', \sprintf('Paie %s rouverte.', FrenchFormat::ofPeriod($last?->getMonth() ?? $book->month($dossier))));
        } else {
            $this->addFlash('payslip_fault', $refusal);
        }

        return $this->redirectToRoute('app_payroll_payslips', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{number}', name: 'app_payroll_payslip', requirements: ['number' => '[A-Z0-9]{1,10}'], methods: ['GET', 'POST'])]
    public function payslip(Dossier $dossier, string $number, Request $request, PayslipBook $book, AssistanceLevels $levels, EntityManagerInterface $entityManager, SickPayProposals $sickPay): Response
    {
        $this->readable($dossier);
        $assistance = self::assistance($dossier, $levels);
        $month = $book->month($dossier);
        [$employees, $index] = $this->place($book, $dossier, $month, $number);
        $employee = $employees[$index];
        $plan = $book->plan($dossier);
        $last = PayslipBook::lastEntries($employee, $month, $plan, $book->annualBonus($employee, $month));
        $fields = PayslipElementFields::of($plan, $last);
        $takesPaidLeave = PayslipElementFields::takesPaidLeave($plan);
        $payslip = $book->payslipOf($employee, $month);
        // A payslip not yet calculated starts on the default method of the absences; a stored one keeps its own.
        $elements = null === $payslip ? new PayslipElements(absenceMethod: AbsenceMethod::DEFAULT) : PayslipElements::fromArray($payslip->getElements());
        $adjustments = PayslipAdjustments::fromArray($payslip?->getAdjustments() ?? []);
        $current = null === $payslip ? ['payslip' => null, 'refusal' => null] : $book->resultOf($payslip);
        // The hours of overtime week by week (step 9B.5b): only where the tool calculates, never at level 0.
        $overtime = false === $assistance?->calculatesPayslip() ? null : $book->overtimeBands($employee, $month);
        // What each public holiday of the month was (step 9D.4), under an agreement that guarantees some.
        $holidays = $book->publicHolidays($employee, $month);
        $typed = $this->typed($fields, $elements) + ($holidays?->typed($elements->publicHolidays) ?? []);
        $cells = [];
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier) || !$this->isCsrfTokenValid('payslip-'.$employee->getId(), $request->request->getString('_token')) || true === $payslip?->isValidated()) {
                throw new NotFoundHttpException('Not yours to change.');
            }
            $typed = $this->posted($request, $fields);
            $cells = PostValue::stringsByKey($request, 'cell');
            foreach (PostValue::stringsByKey($request, 'publicHolidays') as $day => $choice) {
                $typed[PublicHolidayMonth::KEY.$day] = $choice;
            }
            $read = PayslipElementsRules::read($fields, $takesPaidLeave, $typed, $last, $holidays);
            $errors = $read['errors'];
            $proposed = null;
            if ($request->request->has('propose') && null !== $read['elements']) {
                // « Proposer le maintien » (step 9A.9a): only where the tool calculates, never at level 0.
                if (false === $assistance?->calculatesPayslip()) {
                    throw new NotFoundHttpException('The proposal is not offered at this level.');
                }
                $proposed = $this->proposeSickPay($sickPay, $employee, $month, $read['elements'], $plan, $errors);
                $read['elements'] = $proposed ?? $read['elements'];
            }
            if (null !== $overtime && null !== $read['elements'] && '' !== $typed['overtimeWeeks']) {
                $read['elements'] = self::proposeOvertime($overtime, $typed['overtimeWeeks'], $read['elements'], $plan, $errors) ?? $read['elements'];
            }
            // « Nourri » or « Indemnisé » beside the meals proposed (step 9D.3), counted on the absences just entered.
            $served = PostValue::trimmed($request, 'proposeMeals');
            if ('' !== $served && null !== $read['elements']) {
                $meals = false === $assistance?->calculatesPayslip() ? null : $book->meals($employee, $month, $read['elements'], $plan);
                $read['elements'] = $meals?->fill($read['elements'], 'provided' === $served) ?? throw new NotFoundHttpException('No meal is proposed here.');
            }
            // « Reprendre » beside the annual bonus (step 9E.3): the absences of the validated payslips and, beyond the text's days, their base pay.
            if ($request->request->has('proposeBonus') && null !== $read['elements']) {
                $absences = false === $assistance?->calculatesPayslip() ? null : $book->annualBonusProposal($employee, $month, $plan);
                $read['elements'] = $absences?->fill($read['elements']) ?? throw new NotFoundHttpException('No annual bonus is proposed here.');
            }
            $lines = PayslipLineCells::read($current['payslip']->rows ?? [], $plan, $adjustments, $cells, PostValue::stringsByKey($request, 'shown'));
            $errors += $lines['errors'];
            $adjustments = $this->addedOrRemoved($request, $plan, $lines['adjustments'], $errors, true === $assistance?->startsPayslipEmpty());
            if (null !== $read['elements'] && [] === $errors) {
                $calculation = $book->calculate($employee, $month, $read['elements'], $plan, $adjustments);
                if (null === $calculation['refusal']) {
                    if (null === $payslip && null !== $calculation['payslip'] && true === $assistance?->startsPayslipEmpty()) {
                        // Level 0: the payslip starts with no line, the student adds each rubrique (Inser).
                        foreach ($calculation['payslip']->rows as $row) {
                            $adjustments = $adjustments->withRemoved($row->code);
                        }
                    }
                    $book->record($employee, $month, $read['elements'], $adjustments);
                    $entityManager->flush();
                    $this->addFlash('status', null === $proposed ? \sprintf('Bulletin de %s calculé.', $employee->getFullName()) : \sprintf('Maintien de salaire proposé et bulletin de %s calculé : les indemnités journalières restent à saisir.', $employee->getFullName()));
                    // A rubrique just added (Inser) is the line typed next: the page opens with its first cell in focus. One
                    // removed (Ctrl+Suppr) leaves the focus on the line beside it, which the page named (step 15.2).
                    $line = PostValue::trimmed($request, 'add') ?: PostValue::trimmed($request, 'line');

                    return $this->redirectToRoute('app_payroll_payslip', ['dossier' => $dossier->getId(), 'number' => $number] + ('' === $line ? [] : ['line' => $line]), Response::HTTP_SEE_OTHER);
                }
                $errors['calculation'] = $calculation['refusal'];
            }
        }

        $status = $payslip?->getStatus() ?? PayslipStatus::ToDo;
        $payslips = $book->payslipsOf($dossier, $month);
        $specs = [];
        foreach ($plan as $spec) {
            $specs[$spec->code] = $spec;
        }
        $shown = null === $current['payslip'] ? [] : array_map(static fn (PayslipRow $row): string => $row->code, $current['payslip']->rows);
        // The line that takes the focus: the one the address names, or the one whose removal was refused.
        $focus = isset($errors['remove']) ? PostValue::trimmed($request, 'remove') : QueryValue::trimmed($request, 'line');
        // The cells stay those of the payslip as it stood when the post is refused: what was typed is shown in them.
        $grid = null === $current['payslip'] || true === $payslip?->isValidated() || !$this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier) ? [] : $current['payslip']->rows;
        [$open, $texts] = $this->openCells($grid, $specs, false === $assistance?->calculatesPayslip());
        $check = null === $current['payslip'] || true === $payslip?->isValidated() ? null : $book->entryCheck($employee, $month, $elements, PayslipAdjustments::fromArray($payslip?->getAdjustments() ?? []), $current['payslip'], $plan, $assistance);
        // The « Contrôles » card of a calculated payslip (G, B, A, and a template, which the teacher checks too).
        $controls = null === $check || $check->typedByStudent || false === $assistance?->controlsPayslip() ? null : $book->controls($employee, $month, $elements, $current['payslip'], $check);

        $forfait = true === $payslip?->isValidated() ? PayslipSnapshot::forfaitOf($payslip->getFrozen() ?? []) : $book->forfaitMention($employee, $month);

        return $this->render('payroll/payslip.html.twig', [
            'dossier' => $dossier,
            'month' => $month,
            'pay_day' => PayslipBook::payDay($month),
            'employee' => $employee,
            'contract' => PayslipContractFigures::of($employee, PayslipBook::payDay($month), true === $payslip?->isValidated() ? $current['payslip'] : null, $plan),
            'status' => $status,
            'payslip' => $payslip,
            'employee_rows' => $employees,
            'statuses' => $this->statuses($employees, $payslips),
            'previous' => $employees[$index - 1] ?? null,
            'next' => $employees[$index + 1] ?? null,
            'fields' => $fields,
            'overtime' => $overtime,
            'meals' => false === $assistance?->calculatesPayslip() ? null : $book->meals($employee, $month, $elements, $plan),
            'annual_bonus' => false === $assistance?->calculatesPayslip() ? null : $book->annualBonusProposal($employee, $month, $plan),
            'public_holidays' => $holidays,
            'holiday_count' => null === $holidays ? null : $book->publicHolidayCount($employee, $month),
            'takes_paid_leave' => $takesPaidLeave,
            'last_entries' => $last,
            'conventional_reference' => $last->severance && $book->hasConventionalReference($employee, $month),
            'typed' => $typed,
            'absence_methods' => AbsenceMethod::options(),
            // The method the payslip shown was calculated with, printed faintly at its foot.
            'absence_method' => null === $payslip ? null : $elements->absenceMethod,
            'cells' => $cells,
            'errors' => $errors,
            'has_establishment' => $book->hasEstablishment($dossier),
            // The forfait of a validated payslip is the one frozen with it, else the fiche's on the pay day.
            'forfait' => $forfait,
            // The base salary of a forfait in days shows no hours, unless its cells are open.
            'days_line' => null === $current['payslip'] ? null : PayslipPrintLines::daysLine($current['payslip'], $forfait),
            'result' => $current['payslip'],
            'refusal' => $current['refusal'],
            'payslip_view' => null === $current['payslip'] ? null : PayslipView::of($current['payslip']),
            'open_cells' => $open,
            'entry_check' => $check,
            'controls' => $controls,
            'assistance' => $assistance,
            'cell_texts' => $texts,
            'focus_line' => \in_array($focus, $shown, true) ? $focus : '',
            'sick_pay' => null === $elements->sickLeave || false === $assistance?->calculatesPayslip() ? null : $this->sickPayView($sickPay, $employee, $month, $elements->sickLeave, $plan),
            'sick_natures' => $book->readsSickLeaveNature($dossier, PayslipBook::payDay($month)) ? SickLeaveNature::cases() : [],
            // Which of the guaranteed net and the law the payslip pays (step 9B.4).
            'sick_pay_verdict' => null === $current['payslip'] ? null : PayslipNetGuarantee::verdict($current['payslip'], $plan),
            'addable' => null === $current['payslip'] ? [] : array_values(array_filter($plan, static fn (PayrollItemSpec $spec): bool => !\in_array($spec->code, $shown, true))),
        ], new Response(null, [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{number}/validate', name: 'app_payroll_payslip_validate', requirements: ['number' => '[A-Z0-9]{1,10}'], methods: ['POST'])]
    public function validate(Dossier $dossier, string $number, Request $request, PayslipBook $book, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $payslip = $this->stored($dossier, $number, $request, $book, 'payslip-validate-');
        $refusal = $book->validate($payslip, $me, self::assistance($dossier, $levels));
        if (null !== $refusal) {
            $this->addFlash('payslip_fault', $refusal);

            return $this->redirectToRoute('app_payroll_payslip', ['dossier' => $dossier->getId(), 'number' => $number], Response::HTTP_SEE_OTHER);
        }
        $entityManager->flush();
        $this->addFlash('status', \sprintf('Bulletin de %s validé.', $payslip->getEmployee()->getFullName()));
        // The next one « À faire » opens (design-ux.md § 4.7), else the month's list.
        $month = $book->month($dossier);
        $employees = $book->employeesOf($dossier, $month);
        $next = $this->firstToDo($employees, $this->statuses($employees, $book->payslipsOf($dossier, $month)), strict: true);

        return null === $next
            ? $this->redirectToRoute('app_payroll_payslips', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('app_payroll_payslip', ['dossier' => $dossier->getId(), 'number' => $next->getRegistrationNumber()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{number}/cancel', name: 'app_payroll_payslip_cancel', requirements: ['number' => '[A-Z0-9]{1,10}'], methods: ['POST'])]
    public function cancel(Dossier $dossier, string $number, Request $request, PayslipBook $book, PayrollPosting $posting, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $payslip = $this->stored($dossier, $number, $request, $book, 'payslip-cancel-');
        // The month's entry, if the payroll wrote one, goes first: deleted or reversed (step 4.5); refused, the payslip stays validated.
        $refusal = $payslip->isValidated() && $payslip->getMonth() == $book->month($dossier) ? $posting->withdraw($dossier, $payslip->getMonth(), $me) : null;
        $refusal ??= $book->cancel($payslip, $me);
        if (null === $refusal) {
            $entityManager->flush();
            $this->addFlash('status', \sprintf('Validation du bulletin de %s annulée : il se modifie et se valide de nouveau.', $payslip->getEmployee()->getFullName()));
        } else {
            $this->addFlash('payslip_fault', $refusal);
        }

        return $this->redirectToRoute('app_payroll_payslip', ['dossier' => $dossier->getId(), 'number' => $number], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{number}/send', name: 'app_payroll_payslip_send', requirements: ['number' => '[A-Z0-9]{1,10}'], methods: ['POST'])]
    public function send(Dossier $dossier, string $number, Request $request, PayslipBook $book, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $payslip = $this->stored($dossier, $number, $request, $book, 'payslip-send-');
        if (!$payslip->isValidated()) {
            throw new NotFoundHttpException('Only a validated payslip is sent.');
        }
        $book->send($payslip, $me);
        $entityManager->flush();
        $this->addFlash('status', \sprintf('Bulletin envoyé à %s (envoi simulé : rien ne quitte Peyra).', $payslip->getEmployee()->getFullName()));

        return $this->redirectToRoute('app_payroll_payslip', ['dossier' => $dossier->getId(), 'number' => $number], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{number}/payslip.pdf', name: 'app_payroll_payslip_pdf', requirements: ['number' => '[A-Z0-9]{1,10}'], methods: ['GET'])]
    public function printed(Dossier $dossier, string $number, PayslipBook $book, PdfRenderer $renderer): Response
    {
        $this->readable($dossier);
        $month = $book->month($dossier);
        [$employees, $index] = $this->place($book, $dossier, $month, $number);
        $employee = $employees[$index];
        $payslip = $book->payslipOf($employee, $month);
        if (null === $payslip || !$payslip->isValidated()) {
            throw new NotFoundHttpException('Only a validated payslip is printed.');
        }
        $result = $book->resultOf($payslip)['payslip'] ?? throw new NotFoundHttpException('A frozen payslip reads.');

        return self::payslipPdf($renderer, $payslip, $result);
    }

    /**
     * The level the payslip is worked at (step 4.4c, review 4.7); none in a template, which the teacher
     * prepares: its payslips are calculated by the tool, their controls never stop it.
     */
    private static function assistance(Dossier $dossier, AssistanceLevels $levels): ?Assistance
    {
        return DossierKind::Template === $dossier->getKind() ? null : Assistance::at($levels->for($dossier));
    }

    private function readable(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier)) {
            throw new NotFoundHttpException('The payroll is closed to this profile.');
        }
    }

    private function mayEnter(Dossier $dossier, Request $request, string $tokenId): void
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier) || !$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
    }

    /** @return array{0: list<Employee>, 1: int} the employees of the month and the place of that one among them */
    private function place(PayslipBook $book, Dossier $dossier, \DateTimeImmutable $month, string $number): array
    {
        $employees = $book->employeesOf($dossier, $month);
        foreach ($employees as $i => $candidate) {
            if ($candidate->getRegistrationNumber() === $number) {
                return [$employees, $i];
            }
        }

        throw new NotFoundHttpException('No payslip of that employee this month.');
    }

    /** The payslip of the month of that employee, for a gesture on it (validate, cancel, send). */
    private function stored(Dossier $dossier, string $number, Request $request, PayslipBook $book, string $tokenPrefix): MonthlyPayslip
    {
        $this->readable($dossier);
        $month = $book->month($dossier);
        [$employees, $index] = $this->place($book, $dossier, $month, $number);
        $employee = $employees[$index];
        $this->mayEnter($dossier, $request, $tokenPrefix.$employee->getId());

        return $book->payslipOf($employee, $month) ?? throw new NotFoundHttpException('No payslip calculated yet.');
    }

    /**
     * A rubrique added (Inser, the list of the plan) or removed (Ctrl+Suppr) by the button that posted;
     * a due rubrique is removed only where the student establishes the payslip from nothing (level 0).
     *
     * @param list<PayrollItemSpec>  $plan
     * @param array<string, string>  $errors
     */
    private function addedOrRemoved(Request $request, array $plan, PayslipAdjustments $adjustments, array &$errors, bool $anyRemovable): PayslipAdjustments
    {
        $add = PostValue::trimmed($request, 'add');
        $remove = PostValue::trimmed($request, 'remove');
        foreach ($plan as $spec) {
            if ($spec->code === $add) {
                return $adjustments->withAdded($add);
            }
            if ($spec->code === $remove) {
                if (!$anyRemovable && !PayslipLineCells::removable($spec)) {
                    $errors['remove'] = \sprintf('La rubrique %s · %s est due : elle ne se retire pas du bulletin.', $spec->code, $spec->label);

                    return $adjustments;
                }

                return $adjustments->withRemoved($remove);
            }
        }

        return $adjustments;
    }

    /**
     * @param list<PayslipRow>                  $rows
     * @param array<array-key, PayrollItemSpec>  $specs by code
     *
     * @return array{0: array<string, list<string>>, 1: array<string, string>} the open cells of each line by code, and what each shows by « code.field »
     */
    private function openCells(array $rows, array $specs, bool $typedOnly): array
    {
        $open = [];
        $texts = [];
        foreach ($rows as $row) {
            $open[$row->code] = PayslipLineCells::open($row, $specs[$row->code] ?? null);
            foreach ($open[$row->code] as $field) {
                // Where the student establishes the payslip (level 0) a cell shows what they typed, never the calculation.
                $texts[$row->code.'.'.$field] = $typedOnly && !$row->isForced($field) ? '' : PayslipLineCells::text($row, $field);
            }
        }

        return [$open, $texts];
    }

    /**
     * @param list<Employee>              $employees
     * @param array<int, MonthlyPayslip>  $payslips
     *
     * @return array<int, PayslipStatus> by employee id
     */
    private function statuses(array $employees, array $payslips): array
    {
        $statuses = [];
        foreach ($employees as $employee) {
            $statuses[(int) $employee->getId()] = ($payslips[(int) $employee->getId()] ?? null)?->getStatus() ?? PayslipStatus::ToDo;
        }

        return $statuses;
    }

    /**
     * The first payslip still to do, or calculated and not validated; with `strict`, none once every
     * one is validated, else the first of the month.
     *
     * @param list<Employee>            $employees
     * @param array<int, PayslipStatus> $statuses  by employee id
     */
    private function firstToDo(array $employees, array $statuses, bool $strict = false): ?Employee
    {
        foreach ([PayslipStatus::ToDo, PayslipStatus::Calculated, PayslipStatus::Modified] as $wanted) {
            foreach ($employees as $employee) {
                if ($wanted === ($statuses[(int) $employee->getId()] ?? PayslipStatus::ToDo)) {
                    return $employee;
                }
            }
        }

        return $strict ? null : ($employees[0] ?? null);
    }

    /**
     * @param list<PayslipElementField> $fields
     *
     * @return array<string, string> what each field shows, by key
     */
    private function typed(array $fields, PayslipElements $elements): array
    {
        $typed = [];
        foreach ($fields as $field) {
            $typed[$field->key()] = $elements->shown($field);
        }
        foreach (['paidLeave' => $elements->paidLeave, 'compensatoryLeave' => $elements->compensatoryLeave] as $prefix => $leave) {
            $typed[$prefix.'.hours'] = null === $leave ? '' : PayslipElements::french($leave->hours);
            $typed[$prefix.'.daysTaken'] = null === $leave ? '' : PayslipElements::french($leave->daysTaken);
            $typed[$prefix.'.daysAcquired'] = null === $leave ? '' : PayslipElements::french($leave->daysAcquired);
            $typed[$prefix.'.referenceGross'] = null === $leave ? '' : PayslipElements::french($leave->referenceGross->toDecimal());
        }
        $severance = $elements->severance;
        $typed['severance.referenceSalary'] = null === $severance ? '' : PayslipElements::french($severance->referenceSalary->toDecimal());
        $typed['severance.conventionalReference'] = null === $severance?->conventionalReference ? '' : PayslipElements::french($severance->conventionalReference->toDecimal());
        $typed['severance.agreed'] = null === $severance?->agreed ? '' : PayslipElements::french($severance->agreed->toDecimal());
        $typed['severance.previousYearGross'] = null === $severance?->previousYearGross ? '' : PayslipElements::french($severance->previousYearGross->toDecimal());
        $typed['unpaidDays'] = 0 === $elements->unpaidDays ? '' : (string) $elements->unpaidDays;
        $typed['absenceMethod'] = $elements->absenceMethod->value;
        // The weeks only fill the hours of the overtime rubriques: they are not kept.
        $typed['overtimeWeeks'] = '';
        $typed['sickLeave.from'] = $elements->sickLeave?->from->format('Y-m-d') ?? '';
        $typed['sickLeave.to'] = $elements->sickLeave?->to->format('Y-m-d') ?? '';
        $typed['sickLeave.nature'] = $elements->sickLeave->nature->value ?? '';

        return $typed;
    }

    /**
     * @param list<PayslipElementField> $fields
     *
     * @return array<string, string>
     */
    private function posted(Request $request, array $fields): array
    {
        $byKind = [];
        foreach ([PayslipElementField::QUANTITY, PayslipElementField::AMOUNT, PayslipElementField::RATE] as $kind) {
            $byKind[$kind] = PostValue::stringsByKey($request, $kind);
        }
        $typed = [];
        foreach ($fields as $field) {
            $typed[$field->key()] = $byKind[$field->kind][$field->code] ?? '';
        }
        foreach (['paidLeave', 'compensatoryLeave'] as $prefix) {
            $leave = PostValue::stringsByKey($request, $prefix);
            foreach (PayslipElementsRules::PAID_LEAVE as $part) {
                $typed[$prefix.'.'.$part] = $leave[$part] ?? '';
            }
        }
        $severance = PostValue::stringsByKey($request, 'severance');
        foreach (PayslipElementsRules::SEVERANCE as $part) {
            $typed['severance.'.$part] = $severance[$part] ?? '';
        }
        $typed['unpaidDays'] = PostValue::trimmed($request, 'unpaidDays');
        $typed['absenceMethod'] = PostValue::trimmed($request, 'absenceMethod');
        $typed['overtimeWeeks'] = PostValue::trimmed($request, 'overtimeWeeks');
        $sickLeave = PostValue::stringsByKey($request, 'sickLeave');
        $typed['sickLeave.from'] = trim($sickLeave['from'] ?? '');
        $typed['sickLeave.to'] = trim($sickLeave['to'] ?? '');
        $typed['sickLeave.nature'] = trim($sickLeave['nature'] ?? '');

        return $typed;
    }

    /**
     * The elements with the month's overtime shared among its rubriques from the hours of each week, or null with the
     * reason in `$errors`.
     *
     * @param list<PayrollItemSpec>  $plan
     * @param array<string, string> $errors
     */
    private static function proposeOvertime(OvertimeBandsClause $clause, string $typed, PayslipElements $elements, array $plan, array &$errors): ?PayslipElements
    {
        $read = AgreementOvertime::weeks($typed, $clause->firstEnteredHour);
        if (null !== $read['error']) {
            $errors['overtimeWeeks'] = $read['error'];

            return null;
        }
        $filled = AgreementOvertime::hoursByCode($clause, $read['weeks'], $plan);
        if ([] !== $filled['missing']) {
            $errors['overtimeWeeks'] = 'Le plan de paie n’a pas de rubrique pour une tranche d’heures supplémentaires (Paramètres de paie › Plan de paie › « Ajouter les rubriques de la convention »).';

            return null;
        }

        return $elements->withProposedHours($filled['codes'], $filled['hours']);
    }

    /**
     * The elements with the hours of the sick pay rubriques the proposal fills, or null with the reason in `$errors`.
     *
     * @param list<PayrollItemSpec>  $plan
     * @param array<string, string>  $errors
     */
    private function proposeSickPay(SickPayProposals $sickPay, Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, array &$errors): ?PayslipElements
    {
        if (null === $elements->sickLeave) {
            $errors['sickLeave'] = 'Le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.';

            return null;
        }
        try {
            $proposal = $sickPay->propose($employee, $month, $elements->sickLeave);
        } catch (\LogicException $error) {
            $errors['sickLeave'] = $error->getMessage();

            return null;
        }
        $filled = SickPayProposals::hoursByCode($proposal['month'], $plan);
        if ([] !== $filled['missing']) {
            $errors['sickLeave'] = \sprintf('Le plan de paie n’a pas de rubrique pour : %s (Paramètres de paie › Plan de paie › « Ajouter les rubriques de la convention »).', implode(', ', array_map(self::rightLabel(...), $filled['missing'])));

            return null;
        }

        return $elements->withProposedHours($filled['codes'], $filled['hours']);
    }

    /**
     * What the « Absences » card shows of the proposal: each run of the month with its rubrique, the hours of absence,
     * the counters read; null when it cannot be made (the reason is then shown).
     *
     * @param list<PayrollItemSpec> $plan
     *
     * @return array{lines: list<array{from: \DateTimeImmutable, to: \DateTimeImmutable, days: int, workingDays: int, hours: BigDecimal, right: string, rate: BigDecimal, origin: SickPayOrigin, code: ?string}>, absenceHours: BigDecimal, absenceDays: int, dailyHours: BigDecimal, counters: SickPayCounters, seniorityMonths: int, netGuarantee: bool, calendarYear: bool, lateCarence: bool, refusal: ?string}
     */
    private function sickPayView(SickPayProposals $sickPay, Employee $employee, \DateTimeImmutable $month, SickLeave $leave, array $plan): array
    {
        try {
            $proposal = $sickPay->propose($employee, $month, $leave);
        } catch (\LogicException $error) {
            return ['lines' => [], 'absenceHours' => BigDecimal::zero(), 'absenceDays' => 0, 'dailyHours' => BigDecimal::zero(), 'counters' => SickPayCounters::none(), 'seniorityMonths' => 0, 'netGuarantee' => false, 'calendarYear' => false, 'lateCarence' => false, 'refusal' => $error->getMessage()];
        }
        $lines = [];
        foreach ($proposal['month']->lines as $line) {
            $lines[] = [
                'from' => $line['from'], 'to' => $line['to'], 'days' => $line['days'], 'workingDays' => $line['workingDays'], 'hours' => $line['hours'],
                'right' => self::rightLabel($line['right']), 'rate' => $line['right']->rate->multipliedBy(100)->strippedOfTrailingZeros(), 'origin' => $line['right']->origin,
                'code' => SickPayProposals::rubrique($line['right'], $plan)?->code,
            ];
        }

        return ['lines' => $lines, 'absenceHours' => $proposal['month']->absenceHours, 'absenceDays' => $proposal['month']->absenceDays, 'dailyHours' => $proposal['month']->dailyHours, 'counters' => $proposal['counters'], 'seniorityMonths' => $proposal['proposal']->seniorityMonths, 'netGuarantee' => $proposal['clause']?->guaranteesNet() ?? false, 'calendarYear' => $proposal['clause']?->isCalendarYear() ?? false, 'lateCarence' => $leave->from < $month && true === $proposal['clause']?->liftsForItsLength($leave->nature, $leave->from, $leave->to), 'refusal' => null];
    }

    private static function rightLabel(SickPayRight $right): string
    {
        return \sprintf('%s, %s période', SickPayOrigin::Legal === $right->origin ? 'légal' : 'conventionnel', 1 === $right->period ? '1re' : ($right->period.'e'));
    }
}
