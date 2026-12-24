<?php

declare(strict_types=1);

namespace App\Controller\Identity;

use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Enum\Dossier\AccessLevel;
use App\Enum\Dossier\DossierArea;
use App\Security\Voter\DossierRightVoter;
use App\Security\Voter\DossierVoter;
use App\Security\Voter\SchoolClassVoter;
use App\Service\Dossier\ClassDossierRow;
use App\Service\Dossier\ClassDossiers;
use App\Service\Dossier\Rights\DossierRights;
use App\Service\EInvoicing\EReporting\ClassEReporting;
use App\Service\Payroll\Filing\ClassSocialFilings;
use App\Service\Tax\Portal\ClassVatFilings;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Classe › Déclarations (design-ux.md § 3.3, gabarit L; step 3.2): the VAT returns the class's dossiers
 * filed on the simulated tax portal - holder, period, day, acknowledgement, VAT due, payment -, each
 * leading to its correction by comparison; and (step 6.3i) the e-reporting of each dossier at its date -
 * periods due, transmitted, late, rejected -, each transmission leading to its comparison with the
 * documents; and (step 13.5) what each dossier filed on the simulated social portal, each filing leading to its
 * receipt. Only the dossiers DossierVoter::VIEW lets the teacher read.
 */
final class ClassTaxFilingsController extends AbstractController
{
    #[Route('/teacher/classes/{id}/tax-filings', name: 'app_teacher_class_tax_filings', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(#[MapEntity] SchoolClass $class, ClassDossiers $dossiers, ClassVatFilings $filings, ClassEReporting $ereporting, ClassSocialFilings $social, DossierRights $rights, #[CurrentUser] User $teacher): Response
    {
        $this->denyAccessUnlessGranted(SchoolClassVoter::VIEW, $class);
        $visible = array_values(array_filter($dossiers->rows($class), fn (ClassDossierRow $row): bool => $this->isGranted(DossierVoter::VIEW, $row->dossier)));
        $rows = array_values(array_filter($visible, fn (ClassDossierRow $row): bool => $this->isGranted(DossierRightVoter::TAX_READ, $row->dossier)));

        return $this->render('classes/tax_filings.html.twig', [
            'class' => $class,
            'filing_rows' => $filings->of($rows),
            'ereporting_rows' => $ereporting->of($rows),
            // PAYROLL_READ less its VIEW, just asked: no query more for each dossier.
            'social_rows' => $social->of(array_values(array_filter($visible, static fn (ClassDossierRow $row): bool => $rights->allows($row->dossier, $teacher, DossierArea::Payroll, AccessLevel::Read)))),
            'history' => !$this->isGranted(SchoolClassVoter::PLACE, $class),
        ]);
    }
}
