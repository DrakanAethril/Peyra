<?php

declare(strict_types=1);

namespace App\Service\Mission\Release;

use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\DossierKind;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Release\DeliveredTemplates;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use App\Service\Mission\CurrentMission;
use App\Service\Shared\Background\TransactionRetry;
use App\Service\Shared\ReleaseTasks;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The missions of the shipped companies (DeliveredMissions) installed in the common library with their answer keys, once
 * each (step 12.4), on the templates `app:release:install-cases` leaves there. It gives none to a class.
 *
 * One `ReleaseTask` and one transaction per mission: nobody sees one whose answer key is not recorded, a run that stopped
 * left the missions before it and nothing of its own. Done, a mission an administrator deleted since is not brought back.
 * A mission whose template is not there - deleted, its content changed, or not installed yet - waits: it is said, and
 * looked for again at the next run. One that fails does not hold the others back.
 *
 * The regulatory files are installed first when a mission is pending: a new one may need a value this version brings (the
 * delay of an event reported, step 13.6), and the deployment script runs `app:regulatory:sync` after the start, beside
 * this. A value an administrator typed stays theirs (RegulatorySync).
 *
 * @phpstan-import-type DeliveredMission from DeliveredMissions
 */
final readonly class ReleaseMissionInstall
{
    public const string TASK_PREFIX = 'mission-';

    /** Who the missions' histories name. */
    public const string ACTOR = 'app:release:install-missions';

    public function __construct(
        private DeliveredMissions $delivered,
        private DemoInstaller $installer,
        private DossierSource $demonstration,
        private DossierCases $cases,
        private DeliveredTemplates $templates,
        private ReleaseCaseInstall $caseInstall,
        private MissionRepository $missions,
        private CurrentMission $currentMission,
        private DossierEraser $eraser,
        private ReleaseTasks $tasks,
        private TransactionRetry $retry,
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<string> the missions whose task is not done, by title and company
     *
     * @phpstan-impure
     */
    public function pending(): array
    {
        return array_map(static fn (array $one): string => \sprintf('%s (%s)', $one[1]['title'], $one[0]->company()->getDenomination()), $this->pendingMissions());
    }

    /**
     * Installs each pending mission whose template is there, in turn.
     *
     * @return array{installed: list<string>, waiting: list<string>, failed: list<string>} what became of each, in French
     */
    public function run(\DateTimeImmutable $now): array
    {
        $said = ['installed' => [], 'waiting' => [], 'failed' => []];
        $pending = $this->pendingMissions();
        if ([] !== $pending) {
            $this->caseInstall->syncRegulatory($now);
        }
        foreach ($pending as [$installer, $one]) {
            $template = $this->templates->current($installer, $one['year']);
            if (null === $template && null === $this->missions->findOneBy(['deliveredAs' => $one['key']])) {
                $said['waiting'][] = \sprintf('%s : son modèle « %s » n’est pas dans la bibliothèque commune, ou son contenu a été modifié', $one['title'], $installer->titleOf($one['year']));
                continue;
            }
            $name = self::TASK_PREFIX.$one['key'];
            try {
                $this->tasks->begin($name, $now);
                $line = null === $this->missions->findOneBy(['deliveredAs' => $one['key']])
                    ? $this->retry->run(fn (): string => $this->install($one, (int) $template?->getId(), $now))
                    : \sprintf('%s : déjà dans la bibliothèque', $one['title']); // installed by a run stopped before it could say so
                $this->entityManager->clear();
                $this->tasks->finish($this->tasks->begin($name, $now), $now, $line);
                $said['installed'][] = $line;
            } catch (\Throwable $error) {
                $this->retry->recover();
                $this->logger->error('La mission livrée « {title} » n’a pas pu être installée ; elle reste à faire.', ['title' => $one['title'], 'exception' => $error]);
                $said['failed'][] = \sprintf('%s : %s', $one['title'], $error->getMessage());
            }
            $this->currentMission->reset();
        }

        return $said;
    }

    /**
     * The mission, its answer key played and recorded, its mark: one transaction, whose failure takes back the rows, then
     * the files its copy was given.
     *
     * @param DeliveredMission $one
     */
    private function install(array $one, int $templateId, \DateTimeImmutable $now): string
    {
        $this->entityManager->clear();
        $this->connection->beginTransaction();
        try {
            $template = $this->entityManager->find(Dossier::class, $templateId) ?? throw new \RuntimeException('Le modèle a été supprimé pendant l’installation.');
            $mission = $one['make']($template, self::ACTOR, $now);
            $mission->deliverAs($one['key']);
            $this->entityManager->flush();
            $line = \sprintf('%s : mission n° %d sur « %s »', $mission->getTitle(), $mission->getId(), $template->getLibraryTitle());
            $this->connection->commit();

            return $line;
        } catch (\Throwable $failure) {
            $copies = $this->unfinishedCopies();
            while ($this->connection->isTransactionActive()) {
                try {
                    $this->connection->rollBack();
                } catch (\Throwable) {
                    break; // a deadlock's victim: TransactionRetry closes the connection
                }
            }
            foreach ($copies as $id) {
                $this->eraser->deleteFilesOf($id);
            }
            throw $failure;
        }
    }

    /** @return list<int> the common answer keys' dossiers whose mission is not marked: this transaction's alone, every other is committed with its mark */
    private function unfinishedCopies(): array
    {
        try {
            return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn(
                'SELECT d.id FROM dossier d JOIN mission_answer_key k ON k.dossier_id = d.id JOIN mission m ON m.id = k.mission_id WHERE d.kind = ? AND d.owner_id IS NULL AND m.delivered_as IS NULL',
                [DossierKind::AnswerKey->value],
            ));
        } catch (\Throwable) {
            return []; // the connection is gone: the server takes the rows back itself
        }
    }

    /** @return list<array{DemoInstaller, DeliveredMission}> */
    private function pendingMissions(): array
    {
        $pending = [];
        foreach ([$this->demonstration, ...array_map(fn (string $slug): DossierSource => $this->cases->find($slug) ?? throw new \LogicException('A case listed is there.'), $this->cases->slugs())] as $source) {
            $installer = $this->installer->from($source);
            foreach ($this->delivered->of($source) as $one) {
                if (true !== $this->tasks->find(self::TASK_PREFIX.$one['key'])?->isDone()) {
                    $pending[] = [$installer, $one];
                }
            }
        }

        return $pending;
    }
}
