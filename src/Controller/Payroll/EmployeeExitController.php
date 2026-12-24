<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Payroll\Agreement\AgreementLevelChoices;
use App\Service\Payroll\Agreement\AgreementNotice;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Exit\FinalSettlement;
use App\Service\Payroll\Exit\JobPeriods;
use App\Service\Payroll\Filing\SocialEventReader;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\PostValue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * An employee's end of contract (lot 4, step 4.2c; design-ux.md § 3.2 « Fin de contrat »): the
 * exit - its reason, the day it was notified, the last day of the contract - saved with F10 or
 * cancelled under PAYROLL_ENTER, and once it is recorded the work certificate generated as a PDF;
 * once the last payslip is validated, the reçu pour solde de tout compte (step 4.4c). Step 4.8a adds
 * what qualifies the exit, the notice waived and paid, the pension right of a conventional termination,
 * and the legal notice proposed (LegalNotice); step 13.2, where the report of the end of contract stands. Read with
 * PAYROLL_READ.
 */
#[Route('/d/{dossier}/payroll/employees/{number}', requirements: ['dossier' => '\d+', 'number' => '[A-Z0-9]{1,10}'])]
final class EmployeeExitController extends AbstractController
{
    use PayrollPdfTrait;

    #[Route('/exit', name: 'app_payroll_employee_exit', methods: ['GET', 'POST'])]
    public function index(Dossier $dossier, string $number, Request $request, EmployeeRepository $employees, EmployeeExits $exits, PayslipBook $book, RegulatoryReader $regulatory, PayrollEstablishmentRepository $establishments, AssistanceLevels $levels, SocialEventReader $events, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $employee = $this->employee($dossier, $number, $employees);
        $draft = ExitDraft::of($employee);
        if ($request->isMethod('POST')) {
            $this->mayChange($dossier, $request, 'exit-'.$employee->getId());
            $draft->reason = PostValue::trimmed($request, 'reason');
            $draft->notifiedOn = PostValue::trimmed($request, 'notifiedOn');
            $draft->exitOn = PostValue::trimmed($request, 'exitOn');
            $draft->ground = PostValue::trimmed($request, 'ground');
            $draft->noticeWaivedFrom = PostValue::trimmed($request, 'noticeWaivedFrom');
            $draft->pensionEntitled = '1' === PostValue::trimmed($request, 'pensionEntitled');
            $fields = $exits->check($draft, $employee);
            $refusal = null === $fields ? null : $exits->refusal($employee, $fields);
            if (null !== $refusal) {
                $draft->errors['exitOn'] = $refusal;
            } elseif (null !== $fields) {
                $changed = $exits->record($employee, $fields, $me);
                $entityManager->flush();
                $this->addFlash('status', $changed ? 'Sortie enregistrée.' : 'Rien à enregistrer : la sortie est inchangée.');

                return $this->redirectToRoute('app_payroll_employee_exit', ['dossier' => $dossier->getId(), 'number' => $number], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('payroll/exit/exit.html.twig', [
            'dossier' => $dossier,
            'employee' => $employee,
            'draft' => $draft,
            'last_payslip' => null === $employee->getExitOn() ? null : $book->payslipOf($employee, $employee->getExitOn()->modify('first day of this month')),
            'reporting' => $events->endReporting($dossier, $employee),
            'notice' => $this->notice($dossier, $employee, $establishments, $regulatory),
            'assistance' => Assistance::at($levels->for($dossier)),
            'ground_options' => array_map(
                static fn (ExitGround $g): array => ['value' => $g->value, 'label' => $g->label()],
                array_values(array_filter(ExitGround::cases(), static fn (ExitGround $g): bool => array_any(ExitReason::cases(), static fn (ExitReason $r): bool => $g->allows($r) && $r->allows($employee->getContractType())))),
            ),
            'reason_options' => array_map(
                static fn (ExitReason $r): array => ['value' => $r->value, 'label' => $r->label()],
                array_values(array_filter(ExitReason::cases(), static fn (ExitReason $r): bool => $r->allows($employee->getContractType()))),
            ),
        ], new Response(null, [] === $draft->errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/exit/cancel', name: 'app_payroll_employee_exit_cancel', methods: ['POST'])]
    public function cancel(Dossier $dossier, string $number, Request $request, EmployeeRepository $employees, EmployeeExits $exits, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $employee = $this->employee($dossier, $number, $employees);
        $this->mayChange($dossier, $request, 'exit-cancel-'.$employee->getId());
        $refusal = $exits->refusal($employee, null);
        if (null !== $refusal) {
            $this->addFlash('status', $refusal);
        } elseif (null !== $employee->getExitOn()) {
            $exits->cancel($employee, $me);
            $entityManager->flush();
            $this->addFlash('status', 'Sortie annulée.');
        }

        return $this->redirectToRoute('app_payroll_employee_exit', ['dossier' => $dossier->getId(), 'number' => $number], Response::HTTP_SEE_OTHER);
    }

    #[Route('/work-certificate.pdf', name: 'app_payroll_employee_work_certificate', methods: ['GET'])]
    public function workCertificate(Dossier $dossier, string $number, EmployeeRepository $employees, PdfRenderer $renderer): Response
    {
        $employee = $this->employee($dossier, $number, $employees);
        $exitOn = $employee->getExitOn() ?? throw new NotFoundHttpException('No exit recorded.');

        return self::pdf($renderer, 'payroll/exit/work_certificate.pdf.html.twig', [
            'pdf' => true,
            'dossier' => $dossier,
            'company' => $dossier->getCompany(),
            'employee' => $employee,
            'periods' => JobPeriods::of(array_map(static fn ($terms): array => ['from' => $terms->getEffectiveFrom(), 'job' => $terms->getJobTitle()], $employee->getTerms()), $exitOn),
        ], 'certificat de travail '.$employee->getRegistrationNumber(), $dossier);
    }

    #[Route('/final-settlement.pdf', name: 'app_payroll_employee_final_settlement', methods: ['GET'])]
    public function finalSettlement(Dossier $dossier, string $number, EmployeeRepository $employees, PayslipBook $book, PdfRenderer $renderer): Response
    {
        $employee = $this->employee($dossier, $number, $employees);
        $exitOn = $employee->getExitOn() ?? throw new NotFoundHttpException('No exit recorded.');
        $payslip = $book->payslipOf($employee, $exitOn->modify('first day of this month'));
        $result = true === $payslip?->isValidated() ? $book->resultOf($payslip)['payslip'] : null;
        if (null === $payslip || null === $result) {
            throw new NotFoundHttpException('The receipt reads the last payslip, validated.');
        }

        return self::pdf($renderer, 'payroll/exit/final_settlement.pdf.html.twig', [
            'pdf' => true,
            'dossier' => $dossier,
            'company' => $dossier->getCompany(),
            'employee' => $employee,
            'month' => $payslip->getMonth(),
            'settlement' => FinalSettlement::of($result, $book->plan($dossier)),
        ], 'recu pour solde de tout compte '.$employee->getRegistrationNumber(), $dossier);
    }

    /**
     * The notice of the recorded exit: the agreement's with its origin when the dossier has one for the employee's level, the
     * law's otherwise, and what the last day of the contract cuts off it.
     *
     * @return array{proposal: ?string, shortfall: ?string}
     */
    private function notice(Dossier $dossier, Employee $employee, PayrollEstablishmentRepository $establishments, RegulatoryReader $regulatory): array
    {
        $reason = $employee->getExitReason();
        $exitOn = $employee->getExitOn();
        if (null === $reason || null === $exitOn) {
            return ['proposal' => null, 'shortfall' => null];
        }
        $notifiedOn = $employee->getExitNotifiedOn();
        $agreement = $establishments->findOfDossier($dossier)?->getAgreement();
        $snapshot = $regulatory->of($dossier)->at($dossier->getDossierDate());
        $clause = null;
        $category = null;
        $coefficient = null;
        if (null !== $agreement && null !== $notifiedOn) {
            $level = $employee->termsAt($notifiedOn)->getAgreementLevel();
            $category = AgreementLevelChoices::categoryOf($agreement, $level)?->code;
            $coefficient = null === $level ? null : $agreement->getLevel($level)?->coefficient;
            $clause = null === $category ? null : AgreementTerms::at($agreement, $regulatory->of($dossier)->at($notifiedOn))->notice();
        }

        $age = $employee->getBirthDate()->diff($exitOn)->y;

        return [
            'proposal' => AgreementNotice::sentence($clause, $category, $agreement?->getIdcc() ?? '', $reason, $employee->getExitGround(), $employee->getHiredOn(), $notifiedOn, $snapshot, $coefficient, $age),
            'shortfall' => AgreementNotice::shortfall($clause, $category, $reason, $employee->getExitGround(), $employee->getHiredOn(), $notifiedOn, $exitOn, $snapshot, $coefficient, $age),
        ];
    }

    private function mayChange(Dossier $dossier, Request $request, string $tokenId): void
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_ENTER, $dossier) || !$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to change.');
        }
    }

    private function employee(Dossier $dossier, string $number, EmployeeRepository $employees): Employee
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier)) {
            throw new NotFoundHttpException('The payroll is closed to this profile.');
        }

        return $employees->findOneByNumber($dossier, $number) ?? throw new NotFoundHttpException('No such employee.');
    }
}
