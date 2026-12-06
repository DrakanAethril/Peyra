<?php

declare(strict_types=1);

namespace App\Enum\Exam;

/**
 * What a line of an exam's journal records (lot 6, step 6.1): each written by the exam's doors alone.
 */
enum ExamEventKind: string
{
    case Prepared = 'prepared';
    case CopyReady = 'copy_ready';
    case CopyFailed = 'copy_failed';
    case Updated = 'updated';
    case ExtraTimeChanged = 'extra_time_changed';
    case Started = 'started';
    case CandidateStarted = 'candidate_started';
    case FirstSeen = 'first_seen';
    case SeenAgain = 'seen_again';
    case Submitted = 'submitted';
    case TimeUp = 'time_up';
    case Extended = 'extended';
    case Suspended = 'suspended';
    case Resumed = 'resumed';
    case Absent = 'absent';
    case Closed = 'closed';
    case Unfrozen = 'unfrozen';

    public function label(): string
    {
        return match ($this) {
            self::Prepared => 'Épreuve préparée',
            self::CopyReady => 'Copie prête',
            self::CopyFailed => 'Copie en échec',
            self::Updated => 'Réglages modifiés',
            self::ExtraTimeChanged => 'Temps majoré modifié',
            self::Started => 'Épreuve démarrée',
            self::CandidateStarted => 'Candidat démarré',
            self::FirstSeen => 'Vu pour la première fois',
            self::SeenAgain => 'Revu après une absence',
            self::Submitted => 'Travail rendu',
            self::TimeUp => 'Temps écoulé',
            self::Extended => 'Prolongation',
            self::Suspended => 'Suspension',
            self::Resumed => 'Reprise',
            self::Absent => 'Absent',
            self::Closed => 'Épreuve close',
            self::Unfrozen => 'Gel levé',
        };
    }
}
