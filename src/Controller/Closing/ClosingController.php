<?php

declare(strict_types=1);

namespace App\Controller\Closing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\Period;
use App\Entity\Identity\User;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Security\Voter\DossierRightVoter;
use App\Security\Voter\DossierVoter;
use App\Service\Accounting\Closing\ClosingChecks;
use App\Service\Accounting\Closing\ClosingReadings;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Immobilisations et clôture › Clôture › Périodes and Exercice (step 3.8; design-ux.md §§ 3.2 and 4.8).
 * Périodes (gabarit L): the months of an exercise and their state; the next to close shows its controls
 * and « Clore la période » (barre de confirmation); a teacher reopens the last closed one. Exercice
 * (gabarit E): the exercise to close - the oldest still open -, its controls, what the closing will do
 * (restore point, brouillard validated, next exercise, à-nouveaux, reversals) and « Clore l'exercice ».
 * Reading: whoever enters the dossier; closing: CLOSE; reopening a period: the teacher (SET_DATE).
 */
#[Route('/d/{dossier}/closing', requirements: ['dossier' => '\d+'])]
final class ClosingController extends AbstractController
{
    #[Route('/periods', name: 'app_closing_periods', methods: ['GET'])]
    public function periods(Dossier $dossier, Request $request, ExerciseRepository $exercises, PeriodRepository $periods, ClosingReadings $readings, AssistanceLevels $levels): Response
    {
        $all = $exercises->findByDossier($dossier);
        $exercise = self::chosenExercise($dossier, $request, $exercises, $readings, $all);
        $list = null === $exercise ? [] : $periods->findByExercise($exercise);
        $next = null;
        $last = null;
        if (null !== $exercise && !$exercise->isClosed()) {
            foreach ($list as $period) {
                if ($period->isClosed()) {
                    $last = $period;
                } elseif (null === $next) {
                    $next = $period;
                }
            }
        }
        $assistance = Assistance::at($levels->for($dossier));
        $checks = null === $next ? [] : ClosingChecks::of($readings->periodFacts($dossier, $next), $assistance);

        return $this->render('closing/periods.html.twig', [
            'dossier' => $dossier,
            'exercises' => $all,
            'exercise' => $exercise,
            'periods' => $list,
            'next' => $next,
            'last' => $last,
            'checks' => $checks,
            'blocked' => ClosingChecks::blocks($checks),
            'controls' => $assistance->runsClosingControls(),
            'can_close' => $this->isGranted(DossierRightVoter::CLOSE, $dossier),
            'can_reopen' => $this->isGranted(DossierVoter::SET_DATE, $dossier),
        ]);
    }

    #[Route('/periods/{start}/close', name: 'app_closing_period_close', requirements: ['start' => '\d{4}-\d{2}'], methods: ['POST'])]
    public function closePeriod(Dossier $dossier, string $start, Request $request, PeriodRepository $periods, Closings $closings, AssistanceLevels $levels, #[CurrentUser] User $me): Response
    {
        if (!$this->isGranted(DossierRightVoter::CLOSE, $dossier) || !$this->isCsrfTokenValid('closing-period-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to close.');
        }
        $period = self::period($dossier, $start, $periods);
        $code = $period->getExercise()->getCode();
        try {
            $validated = $closings->closePeriod($dossier, $period, $me, Assistance::at($levels->for($dossier)));
            $this->addFlash('status', \sprintf('Période %s close%s.', mb_strtolower($period->getLabel()), $validated > 0 ? \sprintf(' : %d %s du brouillard %s', $validated, $validated > 1 ? 'écritures' : 'écriture', $validated > 1 ? 'validées' : 'validée') : ''));
        } catch (ClosingRefused $refused) {
            foreach ($refused->reasons as $reason) {
                $this->addFlash('closing_fault', $reason);
            }
        }

        return $this->redirectToRoute('app_closing_periods', ['dossier' => $dossier->getId(), 'exercise' => $code], Response::HTTP_SEE_OTHER);
    }

    #[Route('/periods/{start}/reopen', name: 'app_closing_period_reopen', requirements: ['start' => '\d{4}-\d{2}'], methods: ['POST'])]
    public function reopenPeriod(Dossier $dossier, string $start, Request $request, PeriodRepository $periods, Closings $closings, #[CurrentUser] User $me): Response
    {
        if (!$this->isGranted(DossierVoter::SET_DATE, $dossier) || !$this->isCsrfTokenValid('closing-reopen-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Only a teacher reopens a period.');
        }
        $period = self::period($dossier, $start, $periods);
        $code = $period->getExercise()->getCode();
        try {
            $closings->reopenPeriod($dossier, $period, $me);
            $this->addFlash('status', \sprintf('Période %s rouverte.', mb_strtolower($period->getLabel())));
        } catch (ClosingRefused $refused) {
            foreach ($refused->reasons as $reason) {
                $this->addFlash('closing_fault', $reason);
            }
        }

        return $this->redirectToRoute('app_closing_periods', ['dossier' => $dossier->getId(), 'exercise' => $code], Response::HTTP_SEE_OTHER);
    }

    #[Route('/exercise', name: 'app_closing_exercise', methods: ['GET'])]
    public function exercise(Dossier $dossier, ExerciseRepository $exercises, PeriodRepository $periods, EntryRepository $entries, ClosingReadings $readings, AssistanceLevels $levels): Response
    {
        $exercise = $readings->exerciseToClose($dossier);
        $assistance = Assistance::at($levels->for($dossier));
        $checks = null === $exercise ? [] : ClosingChecks::of($readings->exerciseFacts($dossier, $exercise), $assistance);
        $next = null === $exercise ? null : $readings->next($dossier, $exercise);
        $openPeriods = null === $exercise ? 0 : \count(array_filter($periods->findByExercise($exercise), static fn (Period $period): bool => !$period->isClosed()));

        return $this->render('closing/exercise.html.twig', [
            'dossier' => $dossier,
            'exercises' => $exercises->findByDossier($dossier),
            'exercise' => $exercise,
            'checks' => $checks,
            'blocked' => ClosingChecks::blocks($checks),
            'controls' => $assistance->runsClosingControls(),
            'opening' => null === $exercise ? null : $readings->opening($exercise, true),
            'drafts' => null === $exercise ? 0 : $entries->countDraftsInExercise($exercise),
            'next' => $next,
            'next_bounds' => null === $exercise ? null : ClosingReadings::nextBounds($exercise),
            'open_periods' => $openPeriods,
            'point_name' => null === $exercise ? '' : ClosingReadings::pointName($exercise),
            'can_close' => $this->isGranted(DossierRightVoter::CLOSE, $dossier),
        ]);
    }

    #[Route('/exercise/close', name: 'app_closing_exercise_close', methods: ['POST'])]
    public function closeExercise(Dossier $dossier, Request $request, ClosingReadings $readings, Closings $closings, AssistanceLevels $levels, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $exercise = $readings->exerciseToClose($dossier);
        if (null === $exercise || !$this->isGranted(DossierRightVoter::CLOSE, $dossier) || !$this->isCsrfTokenValid('closing-exercise-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Not yours to close.');
        }
        if ($exercise->getCode() !== $request->request->getString('exercise')) {
            $this->addFlash('closing_fault', 'L’exercice à clore a changé depuis l’affichage de la page : relisez-la.');

            return $this->redirectToRoute('app_closing_exercise', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
        }
        $assistance = Assistance::at($levels->for($dossier));
        $code = $exercise->getCode();
        try {
            $outcome = $closings->closeExercise($dossier, $exercise, $me, $assistance, $clock->now());
            $parts = [\sprintf('Exercice %s clos', $code)];
            if ($outcome->validated > 0) {
                $parts[] = \sprintf('%d %s du brouillard %s', $outcome->validated, $outcome->validated > 1 ? 'écritures' : 'écriture', $outcome->validated > 1 ? 'validées' : 'validée');
            }
            $parts[] = null === $outcome->opening ? \sprintf('exercice %s %s sans à-nouveaux', $outcome->next->getCode(), $outcome->nextOpened ? 'ouvert' : 'prêt') : \sprintf('à-nouveaux %s de l’exercice %s générés', $outcome->opening->getNumberLabel(), $outcome->next->getCode());
            if (true === $outcome->reversalsPosted) {
                $parts[] = 'extournes passées au brouillard';
            } elseif (false === $outcome->reversalsPosted) {
                $parts[] = 'extournes à passer (Travaux d’inventaire)';
            }
            $this->addFlash('status', implode(', ', $parts).'.');
        } catch (ClosingRefused $refused) {
            foreach ($refused->reasons as $reason) {
                $this->addFlash('closing_fault', $reason);
            }
        }

        return $this->redirectToRoute('app_closing_exercise', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    /**
     * The exercise named by `exercise` (its code), else the one of the dossier's date, else the one to close, else the latest.
     *
     * @param list<Exercise> $all
     */
    private static function chosenExercise(Dossier $dossier, Request $request, ExerciseRepository $exercises, ClosingReadings $readings, array $all): ?Exercise
    {
        $code = QueryValue::trimmed($request, 'exercise');
        foreach ($all as $one) {
            if ($one->getCode() === $code) {
                return $one;
            }
        }

        return $exercises->findAt($dossier, $dossier->getDossierDate()) ?? $readings->exerciseToClose($dossier) ?? ($all[0] ?? null);
    }

    private static function period(Dossier $dossier, string $start, PeriodRepository $periods): Period
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $start.'-01');
        $period = false === $day ? null : $periods->findAt($dossier, $day);
        if (null === $period || $period->getStartsOn()->format('Y-m') !== $start) {
            throw new NotFoundHttpException('No such period.');
        }

        return $period;
    }
}
