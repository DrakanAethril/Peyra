<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Repository\Mission\SageDepositRepository;
use App\Security\Voter\SageDepositVoter;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Sage\SageDepositQueue;
use App\Service\Mission\Sage\SageDeposits;
use App\Service\Mission\Sage\SageDepositTarget;
use App\Service\Shared\Storage\UploadPolicy;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * « Déposer mon export Sage » (lot 8, step 8.4; conception § 15): the screen of a copy whose mission
 * is played on Sage - the file of the student's Sage, read at once (a refusal comes back under the
 * field, 422, nothing recorded) - and the page of a deposit, which follows its making (the copy's
 * live topic, and asking again while it is made) then reports what was read. Who deposits is
 * SageDepositVoter::DEPOSIT; whoever reads the copy reads its deposits. A copy whose mission is
 * played in Peyra has neither: a 404.
 */
#[Route('/d/{dossier}/mission/sage', requirements: ['dossier' => '\d+'])]
final class SageDepositController extends AbstractController
{
    /** The largest export read: ten thousand entries of eighteen zones weigh a few megabytes. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    #[Route('', name: 'app_mission_sage', methods: ['GET', 'POST'])]
    public function deposit(Dossier $dossier, Request $request, CurrentMission $current, SageDeposits $deposits, SageDepositRepository $history, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($dossier, $current);
        $may = $this->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $dossier));
        $policy = self::policy();
        $error = null;
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if (!$may || !$this->isCsrfTokenValid('sage-deposit-'.$dossier->getId(), $request->request->getString('_token'))) {
                throw new NotFoundHttpException('Not yours to deposit.');
            }
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                $error = 'Choisissez le fichier exporté depuis Sage.';
            } elseif (null !== ($refusal = $policy->refusalOf($file))) {
                $error = $refusal;
            } else {
                $result = $deposits->receive($assignment, $dossier, (string) file_get_contents($file->getPathname()), $file->getClientOriginalName(), $me, $clock->now());
                if ($result instanceof SageDeposit) {
                    return $this->redirectToRoute('app_mission_sage_show', ['dossier' => $dossier->getId(), 'deposit' => $result->getId()], Response::HTTP_SEE_OTHER);
                }
                $error = $result->message;
            }
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return $this->render('mission/sage/deposit.html.twig', [
            'dossier' => $dossier,
            'assignment' => $assignment,
            'may' => $may,
            'error' => $error,
            'accept' => $policy->accept(),
            'deposits' => $history->findForCopy($assignment, $dossier),
        ], new Response(status: $status));
    }

    #[Route('/{deposit}', name: 'app_mission_sage_show', requirements: ['deposit' => '\d+'], methods: ['GET'])]
    public function show(Dossier $dossier, #[MapEntity(id: 'deposit')] SageDeposit $deposit, CurrentMission $current, SageDepositQueue $queue): Response
    {
        $assignment = $this->assignment($dossier, $current);
        if ($deposit->getCopy() !== $dossier || $deposit->getAssignment() !== $assignment) {
            throw new NotFoundHttpException('Not a deposit of this copy.');
        }
        // The page asks again every two seconds while the deposit is made: each time, a waiting
        // one is made after the answer (SageDepositWorkListener), under its lock.
        if ($deposit->isWaiting()) {
            $queue->add($deposit);
        }

        return $this->render('mission/sage/show.html.twig', [
            'dossier' => $dossier,
            'assignment' => $assignment,
            'deposit' => $deposit,
            'report' => $deposit->getReport(),
            'may' => $this->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $dossier)),
        ]);
    }

    /** « Relancer » a deposit that failed: whoever may deposit for the copy. */
    #[Route('/{deposit}/retry', name: 'app_mission_sage_retry', requirements: ['deposit' => '\d+'], methods: ['POST'])]
    public function retry(Dossier $dossier, #[MapEntity(id: 'deposit')] SageDeposit $deposit, Request $request, CurrentMission $current, SageDeposits $deposits): Response
    {
        $assignment = $this->assignment($dossier, $current);
        if ($deposit->getCopy() !== $dossier || $deposit->getAssignment() !== $assignment
            || !$this->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $dossier))
            || !$this->isCsrfTokenValid('sage-deposit-'.$dossier->getId(), $request->request->getString('_token'))
            || !$deposits->retry($deposit)) {
            throw new NotFoundHttpException('Not a failed deposit of yours to relaunch.');
        }

        return $this->redirectToRoute('app_mission_sage_show', ['dossier' => $dossier->getId(), 'deposit' => $deposit->getId()], Response::HTTP_SEE_OTHER);
    }

    public static function policy(): UploadPolicy
    {
        return UploadPolicy::platform()->restrictTo('txt', 'csv')->limitedTo(self::MAX_BYTES);
    }

    private function assignment(Dossier $dossier, CurrentMission $current): MissionAssignment
    {
        $assignment = $current->assignmentOf($dossier);
        if (null === $assignment || !$assignment->getMission()->isOnSage()) {
            throw new NotFoundHttpException('This copy plays no mission on Sage.');
        }

        return $assignment;
    }
}
