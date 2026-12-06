<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Mission\PositioningLevel;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Security\Voter\DistributionVoter;
use App\Security\Voter\SageDepositVoter;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamTimeText;
use App\Service\Mission\Correction\CorrectionBoard;
use App\Service\Mission\Correction\LiasseCorrections;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\Sage\SageDepositTarget;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Correction comparée (step 2.11b; maquette 7, design-ux.md § 4.10 points 5 to 8, gabarit X): the
 * copies of a mission given to a distribution - by student or by error -, then one copy at a time,
 * the answer key's entries face to the student's, « Lecture de l'écart », the positioning proposed by
 * activity and decided by the teacher with a comment (`F10` saves and goes to the next copy, `F7` /
 * `F8` previous and next), and « Publier la correction ». The distribution's author's
 * (DistributionVoter::MANAGE), like the follow-up: anybody else, students included, gets a 404.
 */
#[Route('/teacher/missions/{id}/correction', requirements: ['id' => '\d+'])]
final class MissionCorrectionController extends AbstractController
{
    #[Route('', name: 'app_mission_correction', methods: ['GET'])]
    public function index(int $id, Request $request, MissionAssignmentRepository $assignments, ExamLocks $exams, MissionCorrections $corrections, SqlCorrections $queries, SageDepositRepository $sageDeposits, ClockInterface $clock): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $board = $corrections->read($assignment, $clock->now());
        $view = 'errors' === QueryValue::string($request, 'view') ? 'errors' : 'students';
        // The queries a copy misses count among its gaps (review 5.8): kept for a copy handed in (7.5).
        $queryGaps = [];
        if (SqlCorrections::concerns($assignment)) {
            foreach ($board->copies as $sheet) {
                $queryGaps[(int) $sheet->dossier->getId()] = $queries->missesOf($assignment, $sheet->dossier);
            }
        }

        return $this->render('mission/correction/index.html.twig', [
            'assignment' => $assignment,
            'exam' => $exams->examOf($assignment),
            'publish_refusal' => $corrections->publishRefusal($assignment),
            'class' => $assignment->getDistribution()->getSchoolClass(),
            'board' => $board,
            'view' => $view,
            'errors' => 'errors' === $view ? $board->byError() : [],
            'query_gaps' => $queryGaps,
            'sage' => $assignment->getMission()->isOnSage() ? [
                'deposits' => $sageDeposits->findLatestByCopy($assignment),
                'may' => [] !== $board->copies && $this->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $board->copies[0]->dossier)),
            ] : null,
        ]);
    }

    #[Route('/{copy}', name: 'app_mission_correction_copy', requirements: ['copy' => '\d+'], methods: ['GET', 'POST'])]
    public function copy(int $id, int $copy, Request $request, MissionAssignmentRepository $assignments, ExamLocks $exams, MissionCorrections $corrections, SqlCorrections $queries, LiasseCorrections $liasses, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $now = $clock->now();
        $board = $corrections->read($assignment, $now);
        $position = $board->position($copy);
        if (null === $position) {
            throw new NotFoundHttpException('Not a copy of this mission.');
        }
        $sheet = $board->copies[$position];
        // An exam copy: the exam and the time granted to this candidate head the screen (step 6.1f).
        $exam = $exams->examOf($assignment);
        $candidate = null === $exam ? null : $exams->candidateOf($sheet->dossier);
        $errors = [];
        $levels = [];
        $comment = $sheet->assessment?->getComment() ?? '';
        foreach ($sheet->assessment?->getLevels() ?? [] as $code => $level) {
            $levels[$code] = (string) $level->value;
        }
        if ($request->isMethod('POST')) {
            $this->checkToken($assignment, $request);
            $levels = PostValue::stringsByKey($request, 'levels');
            $comment = PostValue::trimmed($request, 'comment');
            try {
                $corrections->decide($assignment, $sheet->dossier, $levels, $comment, $me, $now);
                $next = $board->copies[$position + 1] ?? null;
                $this->addFlash('status', \sprintf('Positionnement %s enregistré.', FrenchFormat::ofName($sheet->name)));

                return null === $next
                    ? $this->redirectToRoute('app_mission_correction', ['id' => $id], Response::HTTP_SEE_OTHER)
                    : $this->redirectToRoute('app_mission_correction_copy', ['id' => $id, 'copy' => $next->dossier->getId()], Response::HTTP_SEE_OTHER);
            } catch (MissionRefused $refused) {
                $errors = $refused->errors;
            }
        }
        foreach ($corrections->activities($assignment) as $activity) {
            $proposal = $sheet->proposalFor($activity['code']);
            if (!isset($levels[$activity['code']]) && null !== $proposal) {
                $levels[$activity['code']] = (string) $proposal->value;
            }
        }

        return $this->render('mission/correction/copy.html.twig', [
            'assignment' => $assignment,
            'exam' => $exam,
            'granted' => null === $exam || null === $candidate ? null : ExamTimeText::granted($exam->getDurationMinutes(), $candidate->getExtraTimePercent(), $candidate->getExtensionMinutes()),
            'class' => $assignment->getDistribution()->getSchoolClass(),
            'board' => $board,
            'copy' => $sheet,
            'position' => $position,
            'previous' => $board->copies[$position - 1] ?? null,
            'next' => $board->copies[$position + 1] ?? null,
            'panels' => $corrections->panels($assignment, $sheet),
            'activities' => $corrections->activities($assignment),
            'levels' => $levels,
            'level_options' => array_map(static fn (PositioningLevel $level): array => ['value' => (string) $level->value, 'label' => $level->label()], PositioningLevel::cases()),
            'comment' => $comment,
            'errors' => $errors,
            'others' => self::others($board, $sheet->gaps, (int) $sheet->dossier->getId()),
            'queries' => $sqlCorrections = $queries->compare($assignment, $sheet->dossier),
            'query_gaps' => SqlCorrections::misses($sqlCorrections),
            'liasse' => $liasses->compare($assignment, $sheet->dossier),
            'einvoicing' => $sheet->einvoicing,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/publish', name: 'app_mission_correction_publish', methods: ['POST'])]
    public function publish(int $id, Request $request, MissionAssignmentRepository $assignments, MissionCorrections $corrections, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $assignment = $this->assignment($id, $assignments);
        $this->checkToken($assignment, $request);
        try {
            $corrections->publish($assignment, $me, $clock->now());
            $this->addFlash('status', 'Correction publiée : chaque étudiant lit ses écarts, son positionnement et votre commentaire.');
        } catch (MissionRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('app_mission_correction', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * How many other copies share each of this copy's gaps.
     *
     * @param list<array{signature: string, text: string}> $gaps
     *
     * @return array<string, int>
     */
    private static function others(CorrectionBoard $board, array $gaps, int $dossierId): array
    {
        $others = [];
        foreach ($gaps as $gap) {
            $others[$gap['signature']] = $board->othersWith($gap['signature'], $dossierId);
        }

        return $others;
    }

    private function assignment(int $id, MissionAssignmentRepository $assignments): MissionAssignment
    {
        $assignment = $assignments->find($id);
        if (null === $assignment || !$this->isGranted(DistributionVoter::MANAGE, $assignment->getDistribution())) {
            throw new NotFoundHttpException('No such mission correction.');
        }

        return $assignment;
    }

    private function checkToken(MissionAssignment $assignment, Request $request): void
    {
        if (!$this->isCsrfTokenValid('mission-correction-'.$assignment->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
    }
}
