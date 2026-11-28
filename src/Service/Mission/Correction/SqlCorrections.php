<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\Dossier\DossierContext;
use App\Service\SqlLab\SqlComparison;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueryFailed;
use App\Service\SqlLab\SqlResult;
use App\Service\SqlLab\SqlResultComparator;
use App\Service\SqlLab\SqlText;

/**
 * The queries of a mission corrected by their result (step 5.6, conception § 7): for each query
 * task, the query the student joined to it - read in their dossier at its « Rendu » point, else as
 * it stands, like DossierCorrections - against the answer key's query, which the server runs on the
 * same dossier's base (SqlDatabaseFile): the student's query itself is never run here, their
 * browser's result is what is compared (SqlResultComparator; the order counts when the answer
 * key's query sorts). Part of the answer key's home: only the teacher's correction screen calls it.
 *
 * @phpstan-type SqlTaskCorrection array{rank: int, title: string, reference: ?string, referenceError: ?string, expected: ?SqlResult, ordered: bool, submitted: ?array{title: string, text: string, result: SqlResult}, comparison: ?SqlComparison}
 */
final readonly class SqlCorrections
{
    public function __construct(
        private MissionAnswerKeyRepository $answerKeys,
        private MissionProgressRepository $progress,
        private SqlQueryRepository $queries,
        private SqlDatabaseFile $databases,
        private DossierContext $context,
    ) {
    }

    /** @return list<SqlTaskCorrection> one per query task of the mission, in its order; empty without one */
    public function compare(MissionAssignment $assignment, Dossier $dossier): array
    {
        $mission = $assignment->getMission();
        $tasks = [];
        foreach ($mission->getTasks() as $rank => $task) {
            if (MissionTaskCheck::Query->value === $task['check']) {
                $tasks[] = ['rank' => $rank + 1] + $task;
            }
        }
        if ([] === $tasks) {
            return [];
        }
        $references = $this->answerKeys->findOneByMission($mission)?->getQueries() ?? [];
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        $source = null !== $point && $point->isReady() ? $point->getSnapshot() : $dossier;

        $submitted = $this->context->within($source, function () use ($tasks): array {
            $joined = [];
            foreach ($tasks as $task) {
                $query = $this->queries->findJoined($task['key']);
                $joined[$task['key']] = null === $query ? null : ['title' => $query->getTitle(), 'text' => $query->getText(), 'result' => $query->getResult()];
            }

            return $joined;
        });

        $path = [] === $references ? null : $this->databases->write($source);
        try {
            $corrections = [];
            foreach ($tasks as $task) {
                $reference = $references[$task['key']] ?? null;
                $expected = null;
                $error = null;
                if (null !== $reference && null !== $path) {
                    try {
                        $expected = SqlDatabaseFile::run($path, $reference);
                    } catch (SqlQueryFailed $failed) {
                        $error = $failed->getMessage();
                    }
                }
                $ordered = null !== $reference && SqlText::ordersRows($reference);
                $mine = $submitted[$task['key']] ?? null;
                $corrections[] = [
                    'rank' => $task['rank'],
                    'title' => $task['title'],
                    'reference' => $reference,
                    'referenceError' => $error,
                    'expected' => $expected,
                    'ordered' => $ordered,
                    'submitted' => $mine,
                    'comparison' => null === $expected || null === $mine ? null : SqlResultComparator::compare($expected, $mine['result'], $ordered),
                ];
            }

            return $corrections;
        } finally {
            if (null !== $path) {
                @unlink($path);
            }
        }
    }
}
