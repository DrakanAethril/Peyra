<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamSessionRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether a dossier is an exam candidate's, and where their time stands (lot 6, step 6.1b): read by
 * ExamGate, DossierVoter, the shell and « Mes dossiers ». The candidate is looked up once per dossier
 * and request - one query, the session, its suspensions and the candidate's extensions joined -, the
 * time is computed at the `now` the caller passes (ExamClock), since a gesture of the request may have
 * moved the candidate's facts. Reset between requests (worker mode).
 *
 * It is also what the doors an exam closes ask (step 6.1c): `refusal()` once the candidate started
 * (restore points, the dossier's date, its deletion), `sessionRefusal()` / `distributionRefusal()` once
 * the session's first start was given (the reset to the starting state, the distribution's date and
 * withdrawal), `examOf()` for a mission given to an exam (comments, pièces sent), `underWayFor()` for a
 * student whose time runs (the confinement, « Se connecter en tant que »).
 */
final class ExamLocks implements ResetInterface
{
    /** Once a candidate started: their dossier changes by their own work alone, while their time runs. */
    public const string STARTED = 'Ce dossier est celui d’une épreuve commencée : il ne change plus que par le travail de son candidat.';

    /** Once the session's first start was given: its distribution stays as it is. */
    public const string SESSION_STARTED = 'Cette distribution est celle d’une épreuve commencée : ni sa date, ni ses dossiers ne se changent plus.';

    /** @var array<int, ExamCandidate|null> by dossier id */
    private array $candidates = [];

    /** @var array<int, true> by session id, the sessions whose first start was given */
    private array $started = [];

    /** @var array<int, list<ExamCandidate>> by student id */
    private array $open = [];

    /** Inside a release's deletion alone (steps 9A.P, 9D.P): no exam keeps its dossiers. */
    private bool $lifted = false;

    public function __construct(private readonly ExamCandidateRepository $repository, private readonly ExamSessionRepository $sessions)
    {
    }

    /** The candidate sitting in this dossier, or null for any other dossier. */
    public function candidateOf(Dossier $dossier): ?ExamCandidate
    {
        $id = $dossier->getId();

        return null === $id ? null : $this->candidateOfId($id);
    }

    /** The candidate sitting in the dossier of this id, or null for any other dossier. */
    public function candidateOfId(int $id): ?ExamCandidate
    {
        if (!\array_key_exists($id, $this->candidates)) {
            $this->load([$id]);
        }

        return $this->candidates[$id];
    }

    /**
     * The candidates of several dossiers at once, one query (« Mes dossiers »).
     *
     * @param list<Dossier> $dossiers
     *
     * @return array<int, ExamCandidate> by dossier id, the exam dossiers only
     */
    public function candidatesOf(array $dossiers): array
    {
        $missing = [];
        foreach ($dossiers as $dossier) {
            $id = $dossier->getId();
            if (null !== $id && !\array_key_exists($id, $this->candidates)) {
                $missing[] = $id;
            }
        }
        $this->load($missing);
        $found = [];
        foreach ($dossiers as $dossier) {
            $candidate = $this->candidates[(int) $dossier->getId()] ?? null;
            if (null !== $candidate) {
                $found[(int) $dossier->getId()] = $candidate;
            }
        }

        return $found;
    }

    /** The dossier's candidate and their time at `now`, or null for any other dossier. */
    public function of(Dossier $dossier, \DateTimeImmutable $now): ?ExamLock
    {
        $candidate = $this->candidateOf($dossier);

        return null === $candidate ? null : new ExamLock($candidate, self::timeOf($candidate, $now));
    }

    /** A candidate's time at `now`, from their facts. */
    public static function timeOf(ExamCandidate $candidate, \DateTimeImmutable $now): ExamTime
    {
        $session = $candidate->getSession();

        return ExamClock::at(
            $candidate->getStartedAt()?->getTimestamp(),
            $session->getDurationMinutes(),
            $candidate->getExtraTimePercent(),
            $candidate->getExtensionMinutes(),
            $session->suspensionSpans(),
            $candidate->getSubmittedAt()?->getTimestamp(),
            $now->getTimestamp(),
        );
    }

    /**
     * Runs the release reset of December 2026 (step 9A.P, the user's decision of 2026-12-08: every dossier
     * handed out goes, the exams' too) with the refusals of an exam that started lifted, so that the doors that
     * delete (the session's, the distribution's, the dossier's) delete it like any other. Beside it, the
     * former versions' deletion alone calls it (step 9D.P, `ExamLocksLiftTest`).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function liftedForReleaseReset(callable $work): mixed
    {
        $this->lifted = true;
        try {
            return $work();
        } finally {
            $this->lifted = false;
        }
    }

    public function isLifted(): bool
    {
        return $this->lifted;
    }

    /** The sentence that refuses a gesture on the dossier once its candidate started, else null. */
    public function refusal(Dossier $dossier): ?string
    {
        $id = $dossier->getId();
        if (null === $id || $this->lifted) {
            return null;
        }
        // A dossier not looked up yet is asked by a scalar read: the doors that delete (DossierEraser) must
        // not bring back into the unit of work an exam it has just let go.
        $started = \array_key_exists($id, $this->candidates)
            ? true === $this->candidates[$id]?->hasStarted()
            : $this->repository->hasStartedInDossier($id);

        return $started ? self::STARTED : null;
    }

    /** The sentence that refuses a gesture on the dossier once its exam's first start was given, else null. */
    public function sessionRefusal(Dossier $dossier): ?string
    {
        $candidate = $this->candidateOf($dossier);

        return null !== $candidate && $this->hasStarted($candidate->getSession()) ? self::SESSION_STARTED : null;
    }

    /** The sentence that refuses a gesture on an exam's distribution once its first start was given, else null. */
    public function distributionRefusal(Distribution $distribution): ?string
    {
        return !$this->lifted && $this->repository->hasStartedInDistribution($distribution) ? self::SESSION_STARTED : null;
    }

    /** The exam a mission was given to, null for a mission given to an ordinary distribution. */
    public function examOf(MissionAssignment $assignment): ?ExamSession
    {
        return $this->sessions->findOneByAssignment($assignment);
    }

    /** The exam the student sits now, their time running or held by a suspension; null otherwise. */
    public function underWayFor(User $student, \DateTimeImmutable $now): ?ExamLock
    {
        $id = (int) $student->getId();
        if (!\array_key_exists($id, $this->open)) {
            $this->open[$id] = $this->repository->findStartedOpenForStudent($student);
            foreach ($this->open[$id] as $candidate) {
                $dossierId = $candidate->getDossier()?->getId();
                if (null !== $dossierId && !\array_key_exists($dossierId, $this->candidates)) {
                    $this->candidates[$dossierId] = $candidate;
                }
            }
        }
        foreach ($this->open[$id] as $candidate) {
            $time = self::timeOf($candidate, $now);
            if ($time->isUnderWay()) {
                return new ExamLock($candidate, $time);
            }
        }

        return null;
    }

    public function reset(): void
    {
        $this->candidates = [];
        $this->started = [];
        $this->open = [];
        $this->lifted = false;
    }

    /** Memoised once true only: a first start is never undone, a gesture of the request may give it. */
    private function hasStarted(ExamSession $session): bool
    {
        $id = (int) $session->getId();
        if (!isset($this->started[$id]) && $this->repository->hasStartedCandidate($session)) {
            $this->started[$id] = true;
        }

        return $this->started[$id] ?? false;
    }

    /** @param list<int> $dossierIds */
    private function load(array $dossierIds): void
    {
        if ([] === $dossierIds) {
            return;
        }
        foreach ($dossierIds as $id) {
            $this->candidates[$id] = null;
        }
        foreach ($this->repository->findByDossierIds($dossierIds) as $candidate) {
            $id = $candidate->getDossier()?->getId();
            if (null !== $id) {
                $this->candidates[$id] = $candidate;
            }
        }
    }
}
