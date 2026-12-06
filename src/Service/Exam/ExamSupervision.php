<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamSession;
use App\Enum\Dossier\DistributionCopyState;
use App\Enum\Exam\ExamEventKind;
use App\Enum\Exam\ExamPresenceState;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Service\Shared\FrenchFormat;

/**
 * Reads an exam's supervision (lot 6, step 6.1d; design-ux.md § 4.11, step 4): one row per candidate -
 * their copy, presence, start, extra time, extensions, planned end, time left, state - and **nothing of
 * their work** (neither tasks nor entries: conformity is read afterwards, at the correction). A
 * resumption not yet answered by an extension is offered back (« Rendre le temps perdu »). Read in a fixed
 * number of queries, whatever the class's size: the candidates with their copies and extensions, the
 * session's suspensions, the journal's resumptions and extensions.
 */
final readonly class ExamSupervision
{
    public function __construct(private ExamCandidateRepository $candidates, private ExamEventRepository $events)
    {
    }

    public function read(ExamSession $session, \DateTimeImmutable $now): ExamSupervisionView
    {
        $candidates = $this->candidates->findBySession($session);
        $lost = $this->pendingResumptions($session, $now);
        $rows = [];
        $counts = ['connected' => 0, 'running' => 0, 'finished' => 0, 'startable' => 0];
        $locked = $session->isClosed() || $session->isSuspended();
        foreach ($candidates as $candidate) {
            $time = ExamLocks::timeOf($candidate, $now);
            $presence = ExamPresence::of($candidate->getLastSeenAt()?->getTimestamp(), $time->isWaiting(), $now->getTimestamp(), $time->isFinished() || null !== $candidate->getAbsentAt());
            $absent = null !== $candidate->getAbsentAt();
            $ready = null !== $candidate->getDossier() && DistributionCopyState::Ready === $candidate->getCopy()->getState();
            $startable = !$locked && !$absent && $time->isWaiting() && $ready;
            $counts['connected'] += \in_array($presence->state, [ExamPresenceState::Ready, ExamPresenceState::Connected], true) ? 1 : 0;
            $counts['running'] += $time->isUnderWay() ? 1 : 0;
            $counts['finished'] += $time->isFinished() ? 1 : 0;
            $counts['startable'] += $startable ? 1 : 0;
            $pending = $time->isUnderWay() ? ($lost[(int) $candidate->getId()] ?? null) : null;
            $rows[] = new ExamSupervisionRow($candidate, $time, $presence, $absent, $startable, $pending['minutes'] ?? null, $pending['reason'] ?? null);
        }

        return new ExamSupervisionView(
            $session,
            $rows,
            $counts,
            $session->openSuspension(),
            null === ExamSessions::closeRefusal($session, $candidates, $now),
            !$session->isClosed() && !$session->isSuspended() && $counts['running'] > 0,
        );
    }

    /**
     * The resumptions written since each candidate's last extension - the minutes they lost, summed, and
     * the reason « Rendre le temps perdu » proposes -, by candidate id.
     *
     * @return array<int, array{minutes: int, reason: string}>
     */
    private function pendingResumptions(ExamSession $session, \DateTimeImmutable $now): array
    {
        /** @var array<int, list<array{int, int, int}>> $spans each [from, to, minutes] */
        $spans = [];
        foreach ($this->events->findBySessionAndKinds($session, [ExamEventKind::SeenAgain, ExamEventKind::Extended]) as $event) {
            $id = (int) $event->getCandidate()?->getId();
            if (ExamEventKind::Extended === $event->getKind()) {
                unset($spans[$id]);
                continue;
            }
            $details = $event->getDetails();
            $from = $details['from'] ?? null;
            $to = $details['to'] ?? null;
            $minutes = $details['minutes'] ?? null;
            if (\is_int($from) && \is_int($to) && \is_int($minutes)) {
                $spans[$id][] = [$from, $to, $minutes];
            }
        }
        $pending = [];
        foreach ($spans as $id => $list) {
            $minutes = 0;
            $parts = [];
            foreach ($list as [$from, $to, $one]) {
                $minutes += $one;
                $parts[] = \sprintf('de %s à %s', FrenchFormat::clock(self::at($from, $now)), FrenchFormat::clock(self::at($to, $now)));
            }
            $pending[$id] = [
                'minutes' => min($minutes, ExamSessions::MAX_EXTENSION),
                'reason' => 'Temps perdu lors d’une coupure '.implode(' et ', $parts),
            ];
        }

        return $pending;
    }

    private static function at(int $epoch, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$epoch))->setTimezone($now->getTimezone());
    }
}
