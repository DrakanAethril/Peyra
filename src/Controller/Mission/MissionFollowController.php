<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Command\Mission\PrepareMissionsCommand;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionPreparation;
use App\Enum\Mission\FollowState;
use App\Enum\Mission\PieceGapType;
use App\Repository\Document\PieceDispatchRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionCommentRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Security\Voter\DistributionVoter;
use App\Security\Voter\DossierVoter;
use App\Security\Voter\SageDepositVoter;
use App\Service\Dossier\Distribution\DistributionRefused;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Exam\ExamLocks;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\PieceGap;
use App\Service\Mission\Follow\MissionComments;
use App\Service\Mission\Follow\MissionFollowBoard;
use App\Service\Mission\Follow\PieceDispatches;
use App\Service\Mission\Follow\PieceDispatchQueue;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\Preparation\MissionPreparations;
use App\Service\Mission\Sage\SageDepositTarget;
use App\Service\Shared\Background\BackgroundCommands;
use App\Service\Shared\DateValue;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Suivi d'une mission (step 2.10; maquette 6, design-ux.md § 4.10, gabarit S): the class's board for a
 * mission given to a distribution - the whole class on one page, redrawn when the follow-up's private
 * topic announces activity, and every minute (« bloqué depuis » reads the real time) -, « Avancer la
 * date des dossiers » (Distributions::moveDate(), the distribution's own gesture), « Envoyer une
 * pièce » (PieceDispatches, in the background), a dossier opened (its ribbon signs what the teacher
 * does) and a comment the student reads in the mission's panel. The distribution's author's
 * (DistributionVoter::MANAGE): anybody else gets a 404.
 */
#[Route('/teacher/missions/{id}/follow', requirements: ['id' => '\d+'])]
final class MissionFollowController extends AbstractController
{
    #[Route('', name: 'app_mission_follow', methods: ['GET'])]
    public function show(int $id, Request $request, MissionAssignmentRepository $assignments, MissionFollowBoard $board, PieceDispatches $pieces, PieceDispatchRepository $dispatches, PieceDispatchQueue $queue, MissionCorrections $corrections, SageDepositRepository $sageDeposits, ClockInterface $clock, ExamLocks $exams, MissionPreparationRepository $preparations, MissionPreparations $preparing): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $exam = $exams->examOf($assignment);
        if (null !== $exam) {
            // An exam is followed by its supervision (lot 6, step 6.1d), without its tasks nor entries.
            return $this->redirectToRoute('app_exam_live', ['id' => $exam->getId()]);
        }
        $now = $clock->now();
        $view = $board->read($assignment, $now);
        $state = FollowState::tryFrom(QueryValue::string($request, 'state'));
        $sent = $dispatches->findByDistribution($assignment->getDistribution());
        $running = false;
        foreach ($sent as $dispatch) {
            if ($dispatch->isRunning()) {
                // The page asks again while dossiers are left to serve: each time, a few more after the answer.
                $queue->add($dispatch);
                $running = true;
            }
        }
        $date = null;
        foreach ($view->rows as $row) {
            $date ??= $row->dossier->getDossierDate();
        }
        // Maquette 6 (review 2.12b): « Où la classe bute » and the conforming entries, read from the
        // compared correction - the teacher's reading, as on « Corriger ».
        $compared = $corrections->read($assignment, $now);
        $conforming = [];
        $wrongly = [];
        foreach ($compared->copies as $copy) {
            if (null !== $copy->comparison) {
                $conforming[(int) $copy->dossier->getId()] = $copy->comparison->entries->conformingCount().' / '.$copy->comparison->entries->expectedCount;
                $wrongly[(int) $copy->dossier->getId()] = \count(array_filter($copy->comparison->pieces->gaps, static fn (PieceGap $gap): bool => PieceGapType::DiscardedWrongly === $gap->type));
            }
        }

        return $this->render('mission/follow.html.twig', [
            'assignment' => $assignment,
            'class' => $assignment->getDistribution()->getSchoolClass(),
            'board' => $view,
            'state' => $state,
            'follow_rows' => $view->filtered($state),
            'states' => array_values(array_filter(FollowState::cases(), static fn (FollowState $one): bool => FollowState::Preparing !== $one || $view->count($one) > 0 || $state === $one)),
            'offers' => array_map(static fn ($document): array => ['value' => (string) $document->getId(), 'label' => PieceDispatches::label($document)], $pieces->offers($assignment->getDistribution())),
            'dispatches' => $sent,
            'running' => $running,
            'preparations' => $preparations->findByAssignment($assignment),
            'retryable' => array_map(static fn (MissionPreparation $one): ?int => $one->getId(), array_values(array_filter($preparations->findByAssignment($assignment), $preparing->mayRetry(...)))),
            'dossier_date' => $date ?? $assignment->getDistribution()->getStartDate(),
            'now' => $now,
            'stumbles' => \array_slice($compared->byError(), 0, 3),
            'compared' => $compared->hasAnswerKey,
            'conforming' => $conforming,
            'discarded_wrongly' => $wrongly,
            'sage' => $this->sage($assignment, $view->rows[0]->dossier ?? null, $sageDeposits),
        ]);
    }

    #[Route('/date', name: 'app_mission_follow_date', methods: ['POST'])]
    public function date(int $id, Request $request, MissionAssignmentRepository $assignments, Distributions $distributions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $this->checkToken($assignment, $request);
        $to = DateValue::parse(PostValue::trimmed($request, 'date'));
        if (null === $to) {
            $this->addFlash('status', 'Dates inchangées : saisissez un jour du calendrier (JJ/MM/AAAA).');
        } else {
            try {
                $counts = $distributions->moveDate($assignment->getDistribution(), $to, $me, $clock->now(), fn (Dossier $dossier): bool => $this->isGranted(DossierVoter::SET_DATE, $dossier));
                $this->addFlash('status', Distributions::dateSentence($to, $counts));
            } catch (DistributionRefused $refused) {
                $this->addFlash('status', $refused->getMessage());
            }
        }

        return $this->redirectToRoute('app_mission_follow', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/piece', name: 'app_mission_follow_piece', methods: ['POST'])]
    public function piece(int $id, Request $request, MissionAssignmentRepository $assignments, PieceDispatches $pieces, PieceDispatchQueue $queue, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $this->checkToken($assignment, $request);
        try {
            $dispatch = $pieces->send($assignment->getDistribution(), PostValue::nullableInt($request, 'piece'), fn (Dossier $dossier): bool => $this->isGranted(DossierVoter::EDIT, $dossier), $me, $clock->now());
            $queue->add($dispatch);
            $count = \count($dispatch->getPending());
            $this->addFlash('status', \sprintf('%s : envoi à %d %s en cours.', $dispatch->getLabel(), $count, $count > 1 ? 'dossiers' : 'dossier'));
        } catch (MissionRefused $refused) {
            $this->addFlash('status', implode(' ', $refused->errors));
        }

        return $this->redirectToRoute('app_mission_follow', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** « Relancer » the preparations of this mission that failed (step 12.4). */
    #[Route('/prepare', name: 'app_mission_follow_prepare', methods: ['POST'])]
    public function prepare(int $id, Request $request, MissionAssignmentRepository $assignments, MissionPreparationRepository $preparations, MissionPreparations $preparing, BackgroundCommands $background, EntityManagerInterface $entityManager, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $this->checkToken($assignment, $request);
        $asked = 0;
        foreach ($preparations->findByAssignment($assignment) as $preparation) {
            if ($preparing->mayRetry($preparation)) {
                $preparing->retry($preparation, $me);
                ++$asked;
            }
        }
        $entityManager->flush();
        if ($asked > 0) {
            $background->start(PrepareMissionsCommand::NAME);
        }
        $this->addFlash('status', 0 === $asked ? 'Aucune préparation à relancer.' : \sprintf('%d préparation%s relancée%s.', $asked, $asked > 1 ? 's' : '', $asked > 1 ? 's' : ''));

        return $this->redirectToRoute('app_mission_follow', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{target}/comment', name: 'app_mission_follow_comment', requirements: ['target' => '\d+'], methods: ['GET', 'POST'])]
    public function comment(int $id, int $target, Request $request, MissionAssignmentRepository $assignments, DistributionCopyRepository $copies, MissionCommentRepository $comments, MissionComments $doors, ClockInterface $clock, ExamLocks $exams, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $exam = $exams->examOf($assignment);
        if (null !== $exam) {
            $this->addFlash('status', MissionComments::EXAM);

            return $this->redirectToRoute('app_exam_live', ['id' => $exam->getId()], Response::HTTP_SEE_OTHER);
        }
        $copy = null;
        foreach ($copies->findByDistribution($assignment->getDistribution()) as $one) {
            if ($one->getDossier()?->getId() === $target) {
                $copy = $one;
            }
        }
        $dossier = $copy?->getDossier();
        if (!$copy instanceof DistributionCopy || null === $dossier || !$this->isGranted(DossierVoter::VIEW, $dossier)) {
            throw new NotFoundHttpException('Not a dossier of this distribution.');
        }
        $body = '';
        $error = null;
        if ($request->isMethod('POST')) {
            $this->checkToken($assignment, $request);
            $body = PostValue::trimmed($request, 'body');
            try {
                $doors->post($assignment, $dossier, $body, $me, $clock->now());
                $this->addFlash('status', \sprintf('Commentaire laissé à %s.', Distributions::holderOf($copy)));

                return $this->redirectToRoute('app_mission_follow', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MissionRefused $refused) {
                $error = $refused->errors['body'] ?? null;
            }
        }

        return $this->render('mission/follow_comment.html.twig', [
            'assignment' => $assignment,
            'class' => $assignment->getDistribution()->getSchoolClass(),
            'dossier' => $dossier,
            'holder' => Distributions::holderOf($copy),
            'comments' => $comments->findFor($assignment, $dossier),
            'body' => $body,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function assignment(int $id, MissionAssignmentRepository $assignments): MissionAssignment
    {
        $assignment = $assignments->find($id);
        if (null === $assignment || !$this->isGranted(DistributionVoter::MANAGE, $assignment->getDistribution())) {
            throw new NotFoundHttpException('No such mission follow-up.');
        }

        return $assignment;
    }

    private function checkToken(MissionAssignment $assignment, Request $request): void
    {
        if (!$this->isCsrfTokenValid('mission-follow-'.$assignment->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
    }

    /**
     * A mission played on Sage: each copy's latest deposit and whether the teacher may deposit for them
     * (the voter answers the same for every copy of the distribution); null for a mission played in Peyra.
     *
     * @return array{deposits: array<int, \App\Entity\Mission\SageDeposit>, may: bool}|null
     */
    private function sage(MissionAssignment $assignment, ?Dossier $first, SageDepositRepository $deposits): ?array
    {
        if (!$assignment->getMission()->isOnSage()) {
            return null;
        }

        return [
            'deposits' => $deposits->findLatestByCopy($assignment),
            'may' => null !== $first && $this->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $first)),
        ];
    }
}
