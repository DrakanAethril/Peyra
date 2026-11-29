<?php

declare(strict_types=1);

namespace App\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Tax\LiasseFiling;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Liasse\LiasseWorkbench;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Fiscalité › Portail fiscal (simulé) › Liasse fiscale (step 3.7b): the tax return as the portal receives
 * it - the company, the exercise, the figures that sum it up -, then « Télédéclarer » (Ctrl Entrée after
 * the confirmation bar, TAX_ENTER): rejected with the portal's motives (explained at G) and nothing kept,
 * or accepted with its acknowledgement, the return then frozen. At G and B a coherence control that fails
 * keeps the button closed (« B : incohérence bloquante »). Reading: TAX_READ. Nothing leaves Peyra.
 */
#[Route('/d/{dossier}/tax/portal/liasse', requirements: ['dossier' => '\d+'])]
final class LiassePortalController extends AbstractController
{
    #[Route('', name: 'app_tax_portal_liasse', methods: ['GET', 'POST'])]
    public function telefile(Dossier $dossier, Request $request, Liasses $liasses, AssistanceLevels $levels, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $bench = $this->bench($dossier, $liasses, $levels);
        if ($bench->isFiled()) {
            return $this->redirectToRoute('app_tax_portal_liasse_receipt', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
        }
        $assistance = Assistance::at($levels->for($dossier));
        $held = $assistance->blocksLiasseOnIncoherence() && [] !== $bench->failing();
        $faults = [];
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if ($held || !$this->isGranted(DossierRightVoter::TAX_ENTER, $dossier) || !$this->isCsrfTokenValid('liasse-filing-'.$dossier->getId(), $request->request->getString('_token'))) {
                throw new NotFoundHttpException('Not yours to file.');
            }
            $outcome = $liasses->file($dossier, $bench, $me);
            if ($outcome instanceof LiasseFiling) {
                $entityManager->flush();

                return $this->redirectToRoute('app_tax_portal_liasse_receipt', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
            }
            $faults = $outcome;
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return $this->render('tax/portal/liasse.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
            'held' => $held,
            'faults' => $faults,
            'explained' => $assistance->explainsPortalRejections(),
        ], new Response(status: $status));
    }

    #[Route('/receipt', name: 'app_tax_portal_liasse_receipt', methods: ['GET'])]
    public function receipt(Dossier $dossier, Liasses $liasses, AssistanceLevels $levels): Response
    {
        $bench = $this->bench($dossier, $liasses, $levels);
        if (!$bench->isFiled()) {
            throw new NotFoundHttpException('Not filed.');
        }

        return $this->render('tax/portal/liasse_receipt.html.twig', [
            'dossier' => $dossier,
            'bench' => $bench,
        ]);
    }

    private function bench(Dossier $dossier, Liasses $liasses, AssistanceLevels $levels): LiasseWorkbench
    {
        if (!$this->isGranted(DossierRightVoter::TAX_READ, $dossier)) {
            throw new NotFoundHttpException('Taxes closed to this profile.');
        }
        $exercise = $liasses->exercise($dossier);
        $assistance = Assistance::at($levels->for($dossier));
        $bench = null === $exercise || !$liasses->isBuiltFor($dossier) ? null : $liasses->workbench($dossier, $exercise, $assistance->feedsLiasse(), $assistance->prefillsTaxResult());

        return $bench ?? throw new NotFoundHttpException('No tax return here.');
    }
}
