<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Exam\ExamKind;
use App\Enum\Exam\ExamProduction;
use App\Repository\Identity\EnrolmentRepository;
use App\Repository\Identity\SchoolClassRepository;
use App\Repository\Mission\MissionRepository;
use App\Security\Voter\SchoolClassVoter;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessions;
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
 * « Nouvelle épreuve » (lot 6, step 6.1a; design-ux.md § 4.11, gabarit E), for a class of the current
 * year: 1. Sujet - one of the teacher's missions, the kind, the title, the duration, the scheduled day and
 * hour; 2. Candidats - the class's students, all ticked, each one's extra time proposed from their
 * aménagements; 3. Réglages - level, behaviour, documents allowed, productions expected; 4. the
 * récapitulatif, then « Préparer l'épreuve » (Ctrl Entrée). Steps are GET pages carrying the choices
 * (ExamChoices); a step whose fields stop the plan is drawn again with its faults. The gesture is the POST
 * of the récapitulatif (ExamSessions::prepare()), which sends to the session's sheet while the copies are
 * made in the background.
 */
#[Route('/teacher/exams/new')]
final class NewExamController extends AbstractController
{
    private const array SUBJECT = ['mission', 'kind', 'title', 'duration', 'date', 'time'];
    private const array CANDIDATES = ['students', 'extra'];
    private const array SETTINGS = ['level', 'behaviour', 'documents'];

    #[Route('', name: 'app_exam_new', methods: ['GET'])]
    public function subject(Request $request, SchoolClassRepository $classes, EnrolmentRepository $enrolments, MissionRepository $missions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $class = $this->schoolClass(QueryValue::nullableInt($request, 'class'), $classes);
        $plan = $this->plan($class, $request, $enrolments, $missions, $clock, $me);

        return $this->step(1, 1, $plan, $missions, $me);
    }

    #[Route('/candidates', name: 'app_exam_new_candidates', methods: ['GET'])]
    public function candidates(Request $request, SchoolClassRepository $classes, EnrolmentRepository $enrolments, MissionRepository $missions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $plan = $this->plan($this->schoolClass(QueryValue::nullableInt($request, 'class'), $classes), $request, $enrolments, $missions, $clock, $me);

        return $this->step(2, $plan->faultsAmong(...self::SUBJECT) ? 1 : 2, $plan, $missions, $me);
    }

    #[Route('/settings', name: 'app_exam_new_settings', methods: ['GET'])]
    public function settings(Request $request, SchoolClassRepository $classes, EnrolmentRepository $enrolments, MissionRepository $missions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $plan = $this->plan($this->schoolClass(QueryValue::nullableInt($request, 'class'), $classes), $request, $enrolments, $missions, $clock, $me);

        return $this->step(3, match (true) {
            $plan->faultsAmong(...self::SUBJECT) => 1,
            $plan->faultsAmong(...self::CANDIDATES) => 2,
            default => 3,
        }, $plan, $missions, $me);
    }

    #[Route('/summary', name: 'app_exam_new_summary', methods: ['GET'])]
    public function summary(Request $request, SchoolClassRepository $classes, EnrolmentRepository $enrolments, MissionRepository $missions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $plan = $this->plan($this->schoolClass(QueryValue::nullableInt($request, 'class'), $classes), $request, $enrolments, $missions, $clock, $me);

        return $this->step(4, match (true) {
            $plan->faultsAmong(...self::SUBJECT) => 1,
            $plan->faultsAmong(...self::CANDIDATES) => 2,
            $plan->faultsAmong(...self::SETTINGS) => 3,
            default => 4,
        }, $plan, $missions, $me);
    }

    #[Route('', name: 'app_exam_prepare', methods: ['POST'])]
    public function prepare(Request $request, SchoolClassRepository $classes, EnrolmentRepository $enrolments, MissionRepository $missions, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $class = $this->schoolClass(PostValue::nullableInt($request, 'class'), $classes);
        if (!$this->isCsrfTokenValid('exam-new-'.$class->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
        $key = PostValue::trimmed($request, 'prepare');
        if (1 !== preg_match('/^[0-9a-f]{32}$/', $key)) {
            throw new NotFoundHttpException('A récapitulatif without its key.');
        }
        $choices = ExamChoices::fromPost($request);
        $plan = $this->planOf($class, $choices, $enrolments, $missions, $clock, $me);
        try {
            $session = $sessions->prepare($plan, $me, $clock->now(), $key);
        } catch (ExamRefused $refused) {
            return $this->render('exam/new_summary.html.twig', [
                'plan' => $plan,
                'step' => 4,
                'error' => $refused->getMessage(),
                'prepare_key' => $key,
            ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        $this->addFlash('status', 'Épreuve préparée : '.mb_lcfirst($plan->sentence()).' Les copies se font en arrière-plan.');

        return $this->redirectToRoute('app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
    }

    /** Draws step `$step`; one asked further on (`$asked`) whose earlier fields stop the plan answers a 422. */
    private function step(int $asked, int $step, ExamPlan $plan, MissionRepository $missions, User $me): Response
    {
        $parameters = ['plan' => $plan];
        $template = match ($step) {
            1 => 'exam/new_subject.html.twig',
            2 => 'exam/new_candidates.html.twig',
            3 => 'exam/new_settings.html.twig',
            default => 'exam/new_summary.html.twig',
        };
        if (1 === $step) {
            $parameters['missions'] = array_values(array_filter([...$missions->findByAuthor($me), ...$missions->findCommon()], static fn (Mission $mission): bool => null !== $mission->getTemplate()));
            $parameters['kinds'] = array_map(static fn (ExamKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()], ExamKind::cases());
        }
        if (3 === $step) {
            $parameters['levels'] = array_map(static fn (AssistanceLevel $level): array => ['value' => $level->value, 'label' => $level->label()], AssistanceLevel::cases());
            $parameters['behaviours'] = array_map(static fn (AccountingBehaviour $behaviour): array => ['value' => $behaviour->value, 'label' => $behaviour->label()], AccountingBehaviour::cases());
            $parameters['productions'] = ExamProduction::cases();
        }
        if (4 === $step) {
            $parameters['error'] = null;
            $parameters['prepare_key'] = bin2hex(random_bytes(16));
        }
        $parameters['step'] = $step;
        // A step's faults are said when it is drawn again, never on its first display.
        $parameters['errors'] = $asked > $step ? $plan->faults : [];

        return $this->render($template, $parameters, new Response(status: $asked > $step ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** A class of the current year the teacher may give an exam to; a 404 otherwise. */
    private function schoolClass(?int $id, SchoolClassRepository $classes): SchoolClass
    {
        $class = null === $id ? null : $classes->find($id);
        if (null === $class || !$this->isGranted(SchoolClassVoter::PLACE, $class)) {
            throw new NotFoundHttpException('Not a class of the current year.');
        }

        return $class;
    }

    private function plan(SchoolClass $class, Request $request, EnrolmentRepository $enrolments, MissionRepository $missions, ClockInterface $clock, User $me): ExamPlan
    {
        return $this->planOf($class, ExamChoices::fromQuery($request, $clock->now()), $enrolments, $missions, $clock, $me);
    }

    private function planOf(SchoolClass $class, ExamChoices $choices, EnrolmentRepository $enrolments, MissionRepository $missions, ClockInterface $clock, User $me): ExamPlan
    {
        $students = array_map(static fn ($enrolment): User => $enrolment->getStudent(), $enrolments->findByClass($class));
        $mission = null === $choices->mission ? null : $missions->find($choices->mission);

        return ExamPlan::of($class, $students, $mission, $me, $choices, $clock->now());
    }
}
