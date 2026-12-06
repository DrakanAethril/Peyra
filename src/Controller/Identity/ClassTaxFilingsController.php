<?php

declare(strict_types=1);

namespace App\Controller\Identity;

use App\Entity\Identity\SchoolClass;
use App\Security\Voter\DossierRightVoter;
use App\Security\Voter\DossierVoter;
use App\Security\Voter\SchoolClassVoter;
use App\Service\Dossier\ClassDossierRow;
use App\Service\Dossier\ClassDossiers;
use App\Service\EInvoicing\EReporting\ClassEReporting;
use App\Service\Tax\Portal\ClassVatFilings;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Classe › Déclarations (design-ux.md § 3.3, gabarit L; step 3.2): the VAT returns the class's dossiers
 * filed on the simulated tax portal - holder, period, day, acknowledgement, VAT due, payment -, each
 * leading to its correction by comparison; and (step 6.3i) the e-reporting of each dossier at its date -
 * periods due, transmitted, late, rejected -, each transmission leading to its comparison with the
 * documents. Only the dossiers DossierVoter::VIEW lets the teacher read.
 */
final class ClassTaxFilingsController extends AbstractController
{
    #[Route('/teacher/classes/{id}/tax-filings', name: 'app_teacher_class_tax_filings', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(#[MapEntity] SchoolClass $class, ClassDossiers $dossiers, ClassVatFilings $filings, ClassEReporting $ereporting): Response
    {
        $this->denyAccessUnlessGranted(SchoolClassVoter::VIEW, $class);
        $rows = array_values(array_filter($dossiers->rows($class), fn (ClassDossierRow $row): bool => $this->isGranted(DossierVoter::VIEW, $row->dossier) && $this->isGranted(DossierRightVoter::TAX_READ, $row->dossier)));

        return $this->render('classes/tax_filings.html.twig', [
            'class' => $class,
            'filing_rows' => $filings->of($rows),
            'ereporting_rows' => $ereporting->of($rows),
            'history' => !$this->isGranted(SchoolClassVoter::PLACE, $class),
        ]);
    }
}
