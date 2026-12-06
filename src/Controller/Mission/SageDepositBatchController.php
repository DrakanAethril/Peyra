<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDepositBatch;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\SageDepositBatchRepository;
use App\Security\Voter\DistributionVoter;
use App\Security\Voter\SageDepositVoter;
use App\Service\Mission\Sage\SageDepositBatches;
use App\Service\Mission\Sage\SageDepositTarget;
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
 * « Déposer les exports Sage » (lot 8, step 8.6; conception § 15): from the follow-up of a mission
 * played on Sage, the teacher sends the class's exports in one go - each file read, the student
 * guessed from its name - then confirms one line per file. The distribution's author's alone
 * (DistributionVoter::MANAGE, and SageDepositVoter::DEPOSIT on each copy); anybody else gets a 404.
 */
#[Route('/teacher/missions/{id}/sage-batch', requirements: ['id' => '\d+'])]
final class SageDepositBatchController extends AbstractController
{
    #[Route('', name: 'app_mission_sage_batch', methods: ['GET', 'POST'])]
    public function send(int $id, Request $request, MissionAssignmentRepository $assignments, SageDepositBatches $doors, SageDepositBatchRepository $waiting, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($assignment, $request);
            $files = [];
            foreach ($request->files->all('files') as $file) {
                if (!$file instanceof UploadedFile) {
                    continue;
                }
                $refusal = SageDepositController::policy()->refusalOf($file);
                $files[] = ['name' => $file->getClientOriginalName(), 'bytes' => null === $refusal ? (string) file_get_contents($file->getPathname()) : null, 'refusal' => $refusal];
            }
            if ([] === $files) {
                $error = 'Choisissez les fichiers exportés depuis Sage, un par étudiant.';
            } else {
                $batch = $doors->create($assignment, $me, $files, $clock->now());

                return $this->redirectToRoute('app_mission_sage_batch_show', ['id' => $id, 'batch' => $batch->getId()], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('mission/sage/batch_send.html.twig', [
            'assignment' => $assignment,
            'class' => $assignment->getDistribution()->getSchoolClass(),
            'accept' => SageDepositController::policy()->accept(),
            'error' => $error,
            'waiting' => $waiting->findOneFor($assignment, $me),
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{batch}', name: 'app_mission_sage_batch_show', requirements: ['batch' => '\d+'], methods: ['GET', 'POST'])]
    public function show(int $id, #[MapEntity(id: 'batch')] SageDepositBatch $batch, Request $request, MissionAssignmentRepository $assignments, SageDepositBatches $doors, #[CurrentUser] User $me, ClockInterface $clock): Response
    {
        $assignment = $this->ownBatch($id, $batch, $assignments, $me);
        $copies = $doors->copiesOf($assignment);
        $valid = [];
        foreach ($copies as $one) {
            $valid[(int) $one['copy']->getId()] = true;
        }
        // What each line stands on: the posted choice, or the guess the first time.
        $choices = [];
        $posted = $request->isMethod('POST');
        if ($posted) {
            $this->checkToken($assignment, $request);
        }
        foreach ($batch->getFiles() as $index => $file) {
            $value = $posted ? $request->request->all('copy')[$index] ?? '' : $file['guess'];
            $copyId = \is_scalar($value) ? (int) $value : 0;
            if ($copyId > 0 && isset($valid[$copyId]) && null === $file['refusal']) {
                $choices[$index] = $copyId;
            }
        }
        $duplicates = SageDepositBatches::duplicates($choices);
        if ($posted && [] === $duplicates) {
            $outcome = $doors->confirm($batch, $choices, fn ($copy): bool => $this->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $copy)), $me, $clock->now());
            $this->addFlash('status', $outcome->sentence());

            return $this->redirectToRoute('app_mission_follow', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('mission/sage/batch.html.twig', [
            'assignment' => $assignment,
            'class' => $assignment->getDistribution()->getSchoolClass(),
            'batch' => $batch,
            'options' => array_map(static fn (array $one): array => ['value' => (string) $one['copy']->getId(), 'label' => $one['holder']], $copies),
            'choices' => $choices,
            'duplicates' => $duplicates,
        ], new Response(status: $posted ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{batch}/abandon', name: 'app_mission_sage_batch_abandon', requirements: ['batch' => '\d+'], methods: ['POST'])]
    public function abandon(int $id, #[MapEntity(id: 'batch')] SageDepositBatch $batch, Request $request, MissionAssignmentRepository $assignments, SageDepositBatches $doors, #[CurrentUser] User $me): Response
    {
        $assignment = $this->ownBatch($id, $batch, $assignments, $me);
        $this->checkToken($assignment, $request);
        $doors->abandon($batch);
        $this->addFlash('status', 'Lot abandonné : aucun export n’a été déposé.');

        return $this->redirectToRoute('app_mission_follow', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    private function ownBatch(int $id, SageDepositBatch $batch, MissionAssignmentRepository $assignments, User $me): MissionAssignment
    {
        $assignment = $this->assignment($id, $assignments);
        if ($batch->getAssignment() !== $assignment || $batch->getCreatedBy() !== $me) {
            throw new NotFoundHttpException('Not your batch.');
        }

        return $assignment;
    }

    private function assignment(int $id, MissionAssignmentRepository $assignments): MissionAssignment
    {
        $assignment = $assignments->find($id);
        if (null === $assignment || !$assignment->getMission()->isOnSage() || !$this->isGranted(DistributionVoter::MANAGE, $assignment->getDistribution()) || $assignment->isCorrectionPublished()) {
            throw new NotFoundHttpException('No such mission played on Sage.');
        }

        return $assignment;
    }

    private function checkToken(MissionAssignment $assignment, Request $request): void
    {
        if (!$this->isCsrfTokenValid('mission-follow-'.$assignment->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
    }
}
