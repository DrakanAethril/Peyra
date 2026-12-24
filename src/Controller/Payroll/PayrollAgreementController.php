<?php

declare(strict_types=1);

namespace App\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Payroll\Agreement\AgreementSheet;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatoryReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Paie et social › Paramètres de paie › Convention collective (step 9A.5, conception § 16.1): the fiche,
 * read only, of the agreement the dossier applies - its grid and minima, each clause in clear with its
 * source and date, in force on the dossier's date - and, under an agreement that guarantees public holidays (1979,
 * step 9D.4), each employee's count of the year. Read with PAYROLL_READ; the agreement is chosen under
 * Établissement.
 */
#[Route('/d/{dossier}/payroll/agreement', requirements: ['dossier' => '\d+'])]
final class PayrollAgreementController extends AbstractController
{
    #[Route('', name: 'app_payroll_agreement', methods: ['GET'])]
    public function show(Dossier $dossier, PayrollEstablishmentRepository $establishments, RegulatoryReader $regulatory, PayslipBook $book): Response
    {
        if (!$this->isGranted(DossierRightVoter::PAYROLL_READ, $dossier)) {
            throw new NotFoundHttpException('The payroll is closed to this profile.');
        }
        $agreement = $establishments->findOfDossier($dossier)?->getAgreement();
        $sheet = null;
        $missing = null;
        if (null !== $agreement) {
            try {
                $sheet = AgreementSheet::of($agreement, $regulatory->of($dossier)->at($dossier->getDossierDate()));
            } catch (MissingRegulatoryValue $missingValue) {
                $missing = $missingValue->getMessage();
            }
        }

        return $this->render('payroll/agreement.html.twig', ['dossier' => $dossier, 'agreement' => $agreement, 'sheet' => $sheet, 'missing' => $missing, 'holiday_counts' => null === $sheet ? [] : $book->publicHolidayCounts($dossier, $dossier->getDossierDate())]);
    }
}
