<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Exam\ExamKind;
use App\Enum\Exam\ExamProduction;
use App\Service\Shared\DateValue;

/**
 * What an exam session is set to (lot 6, step 6.1a), chosen at the preparation and changed until the
 * first start: kind, title, duration (5 to 600 minutes), the indicative real moment it is scheduled at,
 * the level and the behaviour it is played at (« Aucun filet » and « Laisser saisir » by default), the
 * documents allowed (a text shown to the candidates) and the productions expected. `read()` is the pure
 * reading of what a form sent, with the sentence of each fault.
 */
final readonly class ExamSettings
{
    public const int MIN_DURATION = 5;
    public const int MAX_DURATION = 600;
    public const int TITLE_MAX = 120;
    public const int DOCUMENTS_MAX = 500;

    /** @param list<ExamProduction> $productions */
    public function __construct(
        public ExamKind $kind,
        public string $title,
        public int $durationMinutes,
        public \DateTimeImmutable $scheduledAt,
        public AssistanceLevel $level,
        public AccountingBehaviour $behaviour,
        public string $allowedDocuments,
        public array $productions,
    ) {
    }

    /**
     * The settings a form sent (texts as typed: `date` ISO, `time` « 14:00 » or « 14 h 00 »), or the
     * faults by field: kind, title, duration, date, time, level, behaviour, documents. `$now` (real
     * time) refuses a day already past: the mission given to the exam is due at the end of that day.
     *
     * @param list<string> $productions
     *
     * @return array{0: self|null, 1: array<string, string>}
     */
    public static function read(string $kind, string $title, string $duration, string $date, string $time, string $level, string $behaviour, string $documents, array $productions, \DateTimeImmutable $now): array
    {
        $faults = [];
        $kindCase = ExamKind::tryFrom($kind);
        if (null === $kindCase) {
            $faults['kind'] = 'Choisissez le type : épreuve blanche ou épreuve.';
        }
        $title = trim($title);
        if ('' === $title) {
            $faults['title'] = 'Donnez un intitulé à l’épreuve.';
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $faults['title'] = \sprintf('L’intitulé tient en %d caractères.', self::TITLE_MAX);
        }
        $minutes = 1 === preg_match('/^\d{1,4}$/', trim($duration)) ? (int) trim($duration) : null;
        if (null === $minutes || $minutes < self::MIN_DURATION || $minutes > self::MAX_DURATION) {
            $faults['duration'] = \sprintf('La durée est un nombre de minutes, de %d à %d.', self::MIN_DURATION, self::MAX_DURATION);
        }
        $day = DateValue::parse($date);
        if (null === $day) {
            $faults['date'] = 'Saisissez la date prévue au format JJ/MM/AAAA.';
        } elseif ($day->format('Y-m-d') < $now->format('Y-m-d')) {
            $faults['date'] = 'La date prévue est passée.';
        }
        $clock = self::time($time);
        if (null === $clock) {
            $faults['time'] = 'Saisissez l’heure prévue, par exemple 14:00.';
        }
        $levelCase = AssistanceLevel::tryFrom($level);
        if (null === $levelCase) {
            $faults['level'] = 'Choisissez un niveau d’assistance.';
        }
        $behaviourCase = AccountingBehaviour::tryFrom($behaviour);
        if (null === $behaviourCase) {
            $faults['behaviour'] = 'Choisissez un comportement des modules.';
        }
        $documents = trim($documents);
        if (mb_strlen($documents) > self::DOCUMENTS_MAX) {
            $faults['documents'] = \sprintf('Les documents autorisés tiennent en %d caractères.', self::DOCUMENTS_MAX);
        }
        if ([] === $faults && null !== $minutes && null !== $day && null !== $clock && null !== $levelCase && null !== $behaviourCase) {
            return [new self($kindCase, $title, $minutes, $day->setTime($clock[0], $clock[1]), $levelCase, $behaviourCase, $documents, ExamProduction::fromValues($productions)), []];
        }

        return [null, $faults];
    }

    /** The end of the scheduled day: when the mission given to the exam is due back (it serves nothing else). */
    public function dueAt(): \DateTimeImmutable
    {
        return $this->scheduledAt->setTime(23, 59, 59);
    }

    /**
     * « 14:00 », « 14h », « 14 h 05 », « 9:30 » as hours and minutes, or null.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function time(string $text): ?array
    {
        if (1 !== preg_match('/^(\d{1,2})\s*(?::|h)\s*(\d{2})?$/i', trim($text), $match)) {
            return null;
        }
        $hours = (int) $match[1];
        $minutes = (int) ($match[2] ?? 0);

        return $hours > 23 || $minutes > 59 ? null : [$hours, $minutes];
    }
}
