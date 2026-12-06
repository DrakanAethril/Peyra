<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamEvent;
use App\Enum\Exam\ExamEventKind;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/**
 * An exam's journal as the author reads and exports it (lot 6, step 6.1f): the lines the exam's doors wrote,
 * oldest first, narrowed to one candidate and / or one kind of event (a line about the whole session has no
 * candidate: it shows when no candidate is asked, and for none else), and the same lines as a table for the
 * CSV and the spreadsheet - the reasons typed by a person pass through the export's text guard.
 */
final class ExamJournalReading
{
    /**
     * @param list<ExamEvent> $events the journal, oldest first
     *
     * @return list<ExamEvent>
     */
    public static function filter(array $events, ?int $candidateId, ?ExamEventKind $kind): array
    {
        return array_values(array_filter($events, static fn (ExamEvent $event): bool => (null === $candidateId || $event->getCandidate()?->getId() === $candidateId)
            && (null === $kind || $event->getKind() === $kind)));
    }

    /** @param list<ExamEvent> $events */
    public static function table(array $events): ExportTable
    {
        $table = new ExportTable('Journal de l’épreuve', [
            new Column('Heure réelle', ColumnKind::Text, 19),
            new Column('Candidat', ColumnKind::Text, 24),
            new Column('Événement', ColumnKind::Text, 26),
            new Column('Auteur', ColumnKind::Text, 24),
            new Column('Détail', ColumnKind::Text, 90),
        ]);
        foreach ($events as $event) {
            $table->add([
                $event->getOccurredAt()->format('d/m/Y H:i:s'),
                $event->getCandidate()?->getStudent()->getDisplayName() ?? '',
                $event->getKind()->label(),
                $event->getActorName(),
                $event->getSentence(),
            ]);
        }

        return $table;
    }
}
