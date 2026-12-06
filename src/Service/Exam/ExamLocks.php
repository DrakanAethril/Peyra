<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Repository\Exam\ExamCandidateRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether a dossier is an exam candidate's, and where their time stands (lot 6, step 6.1b): read by
 * ExamGate, DossierVoter, the shell and « Mes dossiers ». The candidate is looked up once per dossier
 * and request - one query, the session, its suspensions and the candidate's extensions joined -, the
 * time is computed at the `now` the caller passes (ExamClock), since a gesture of the request may have
 * moved the candidate's facts. Reset between requests (worker mode).
 */
final class ExamLocks implements ResetInterface
{
    /** @var array<int, ExamCandidate|null> by dossier id */
    private array $candidates = [];

    public function __construct(private readonly ExamCandidateRepository $repository)
    {
    }

    /** The candidate sitting in this dossier, or null for any other dossier. */
    public function candidateOf(Dossier $dossier): ?ExamCandidate
    {
        $id = $dossier->getId();
        if (null === $id) {
            return null;
        }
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

    public function reset(): void
    {
        $this->candidates = [];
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
