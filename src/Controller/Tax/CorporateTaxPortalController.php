<?php

declare(strict_types=1);

namespace App\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxSlip;
use App\Service\Tax\Corporate\CorporateTaxWorkbench;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fiscalité › Portail fiscal (simulé) › Impôt sur les sociétés (step 3.7a; design-ux.md § 3.2): a relevé
 * of corporate tax as the portal receives it - an instalment (2571) or a balance (2572): the company,
 * the exercise, the due date, the amount - and « Télédéclarer et payer » (Ctrl Entrée after the
 * confirmation bar, TAX_ENTER), which hands the payment's entry to the gateway; once an entry of its
 * pièce stands, the relevé reads « reçu et payé ». Reading: TAX_READ. Nothing leaves Peyra.
 */
#[Route('/d/{dossier}/tax/portal/corporate/{exercise}/{slip}', requirements: ['dossier' => '\d+', 'exercise' => '[A-Za-z0-9-]{1,20}', 'slip' => 'ac[1-4]|balance'])]
final class CorporateTaxPortalController extends AbstractController
{
    #[Route('', name: 'app_tax_portal_corporate', methods: ['GET'])]
    public function show(Dossier $dossier, string $exercise, string $slip, CorporateTaxReturns $returns, AssistanceLevels $levels): Response
    {
        [$bench, $found] = $this->slip($dossier, $exercise, $slip, $returns, $levels);
        $assistance = Assistance::at($levels->for($dossier));
        $proposal = $this->payable($dossier, $bench, $found, $returns, $levels) ? $returns->paymentProposal($dossier, $found) : null;

        return $this->render('tax/portal/corporate.html.twig', [
            'dossier' => $dossier,
            'slip' => $found,
            'proposal' => $proposal,
            'check' => null === $proposal ? null : $returns->check($dossier, $proposal),
            'behaviour' => $returns->behaviour($dossier),
            'blocked' => $found->isBalance() && $assistance->blocksTaxResultOnGaps() && [] !== $bench->gaps(),
            'explained' => $assistance->explainsPortalRejections(),
        ]);
    }

    /** « Télédéclarer et payer »: the payment's entry through the gateway, once. */
    #[Route('/pay', name: 'app_tax_portal_corporate_pay', methods: ['POST'])]
    public function pay(Dossier $dossier, string $exercise, string $slip, Request $request, CorporateTaxReturns $returns, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        [$bench, $found] = $this->slip($dossier, $exercise, $slip, $returns, $levels);
        $proposal = $this->payable($dossier, $bench, $found, $returns, $levels) ? $returns->paymentProposal($dossier, $found) : null;
        if (null === $proposal || !$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || AccountingBehaviour::LetEnter === $returns->behaviour($dossier) || !$this->isCsrfTokenValid('corporate-tax-pay-'.$dossier->getId().'-'.$exercise.'-'.$slip, $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Nothing to pay here.');
        }
        $check = $returns->post($dossier, $proposal, $me);
        if ($check->posted) {
            $entityManager->flush();
            $this->addFlash('status', \sprintf('Relevé %s reçu ; écriture %s passée au brouillard.', $found->form(), $proposal->document));
        } else {
            $this->addFlash('error', 'Le paiement n’est pas passé : '.implode(' ', array_unique([...array_values($check->errors), ...array_map(static fn ($control): string => $control->message, array_filter($check->controls(), static fn ($control): bool => $control->blocking))])));
        }

        return $this->redirectToRoute('app_tax_portal_corporate', ['dossier' => $dossier->getId(), 'exercise' => $exercise, 'slip' => $slip], Response::HTTP_SEE_OTHER);
    }

    /** @return array{0: CorporateTaxWorkbench, 1: CorporateTaxSlip} */
    private function slip(Dossier $dossier, string $exercise, string $key, CorporateTaxReturns $returns, AssistanceLevels $levels): array
    {
        if (!$this->isGranted(DossierRightVoter::TAX_READ, $dossier)) {
            throw new NotFoundHttpException('Taxes closed to this profile.');
        }
        $assistance = Assistance::at($levels->for($dossier));
        $current = $returns->exercise($dossier);
        $bench = null === $current ? null : $returns->workbench($dossier, $current, $assistance->prefillsTaxResult());
        $found = null === $bench ? null : $returns->slip($dossier, $bench, $assistance->calculatesCorporateTax($this->isGranted('ROLE_TEACHER')), $exercise, $key);
        if (null === $bench || null === $found) {
            throw new NotFoundHttpException('No such relevé.');
        }

        return [$bench, $found];
    }

    /** Not paid yet, and not a balance a gap with the books still holds back (G and B). */
    private function payable(Dossier $dossier, CorporateTaxWorkbench $bench, CorporateTaxSlip $slip, CorporateTaxReturns $returns, AssistanceLevels $levels): bool
    {
        return !$slip->isPaid() && !($slip->isBalance() && Assistance::at($levels->for($dossier))->blocksTaxResultOnGaps() && [] !== $bench->gaps());
    }
}
