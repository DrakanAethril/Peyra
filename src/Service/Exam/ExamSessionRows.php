<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Enum\Dossier\DistributionCopyState;
use App\Enum\Exam\ExamSessionState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Exam\ExamSuspensionRepository;

/**
 * Reads Classe › Épreuves (lot 6, step 6.1a): a class's sessions with their candidates and the state read
 * from their facts (ExamSessionStatus), in a fixed number of queries.
 */
final readonly class ExamSessionRows
{
    public function __construct(
        private ExamSessionRepository $sessions,
        private ExamCandidateRepository $candidates,
        private ExamSuspensionRepository $suspensions,
        private DistributionCopyRepository $copies,
    ) {
    }

    /** @return list<array{session: ExamSession, state: ExamSessionState, candidates: int, started: int}> */
    public function ofClass(SchoolClass $class): array
    {
        return $this->rows($this->sessions->findByClass($class));
    }

    /** The state of one session. */
    public function stateOf(ExamSession $session): ExamSessionState
    {
        return $this->rows([$session])[0]['state'];
    }

    /**
     * @param list<ExamSession> $sessions
     *
     * @return list<array{session: ExamSession, state: ExamSessionState, candidates: int, started: int}>
     */
    private function rows(array $sessions): array
    {
        $counts = $this->candidates->countsBySession($sessions);
        $suspended = $this->suspensions->suspendedAmong($sessions);
        $copies = $this->copies->countByState(array_map(static fn (ExamSession $session) => $session->getDistribution(), $sessions));
        $rows = [];
        foreach ($sessions as $session) {
            $id = (int) $session->getId();
            $byState = $copies[(int) $session->getDistribution()->getId()] ?? [];
            $pending = ($byState[DistributionCopyState::Waiting->value] ?? 0) + ($byState[DistributionCopyState::Copying->value] ?? 0);
            $started = $counts[$id]['started'] ?? 0;
            $rows[] = [
                'session' => $session,
                'state' => ExamSessionStatus::of($session->isClosed(), \in_array($id, $suspended, true), $started, $pending, $counts[$id]['candidates'] ?? 0, $counts[$id]['settled'] ?? 0),
                'candidates' => $counts[$id]['candidates'] ?? 0,
                'started' => $started,
            ];
        }

        return $rows;
    }
}
