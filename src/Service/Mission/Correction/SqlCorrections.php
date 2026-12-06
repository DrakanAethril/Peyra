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
use App\Service\SqlLab\SqlVerdict;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;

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
        #[Autowire(service: 'peyra.sql_corrections')]
        private CacheInterface $cache,
    ) {
    }

    /**
     * How many query tasks a copy misses, for the copies' list. Each copy's base costs about 0,2 s
     * (7 s for a class of 35, step 7.5): a copy handed in is read at its « Rendu » point, which never
     * changes, so its count is kept, keyed by that point and by the mission's tasks and answer-key
     * queries; a copy still at work is counted again at each display.
     */
    public function missesOf(MissionAssignment $assignment, Dossier $dossier): int
    {
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        if (null === $point || !$point->isReady()) {
            return self::misses($this->compare($assignment, $dossier));
        }
        $mission = $assignment->getMission();
        $version = hash('xxh128', json_encode([$mission->getTasks(), $this->answerKeys->findOneByMission($mission)?->getQueries() ?? []], \JSON_THROW_ON_ERROR));

        return $this->cache->get(\sprintf('misses.%d.%d.%s', (int) $assignment->getId(), (int) $point->getSnapshot()->getId(), $version), fn (): int => self::misses($this->compare($assignment, $dossier)));
    }

    /**
     * How many query tasks a copy misses (review 5.8: the copies' list and badge read « aucun écart »
     * over a wrong query): an answer key's query the student's result does not match, or no query
     * joined to the task. A task whose answer key has no query counts for nothing.
     *
     * @param list<SqlTaskCorrection> $corrections
     */
    public static function misses(array $corrections): int
    {
        return \count(array_filter($corrections, static fn (array $one): bool => null !== $one['expected'] && SqlVerdict::Same !== $one['comparison']?->verdict));
    }

    /**
     * Whether the mission has a query task: only then does its correction run queries. Never on a
     * mission played on Sage (step 8.7): only its entries are compared.
     */
    public static function concerns(MissionAssignment $assignment): bool
    {
        if ($assignment->getMission()->isOnSage()) {
            return false;
        }
        foreach ($assignment->getMission()->getTasks() as $task) {
            if (MissionTaskCheck::Query->value === $task['check']) {
                return true;
            }
        }

        return false;
    }

    /** @return list<SqlTaskCorrection> one per query task of the mission, in its order; empty without one */
    public function compare(MissionAssignment $assignment, Dossier $dossier): array
    {
        if (!self::concerns($assignment)) {
            return [];
        }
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
