<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\ReleaseTasks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The company cases the repository ships (`fixtures/cases/`) installed in the common library on their own, once each, at
 * the first start of production that carries them (step 9B.P). It only adds: the case's templates as `app:demo:install
 * --case` makes them, one already there left as it is; the demonstration, the dossiers handed out, the missions and the
 * teachers' templates are neither read nor written.
 *
 * One `ReleaseTask` per case says it began, then that it was done: done, a template a référent deleted since is not
 * brought back. Each template is one transaction (DemoInstaller), so a run that stopped left either a whole template or
 * none, and the next run installs what is missing.
 */
final readonly class ReleaseCaseInstall
{
    public const string TASK_PREFIX = 'install-case-';

    /** Under this command's name, which the templates' histories carry: as a case installed by hand. */
    private const string ACTOR = 'app:demo:install';

    public function __construct(
        private DossierCases $cases,
        private DemoInstaller $installer,
        private RegulatorySync $regulatory,
        private ReleaseTasks $tasks,
        private LockFactory $locks,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<string> the cases whose task is not done, by name */
    public function pending(): array
    {
        return array_values(array_filter($this->cases->slugs(), fn (string $slug): bool => true !== $this->tasks->find(self::TASK_PREFIX.$slug)?->isDone()));
    }

    /**
     * Installs each pending case, in turn; a failure stops there, the cases before it done.
     *
     * @return array<string, list<string>> by case, what was done with each of its templates
     */
    public function run(\DateTimeImmutable $now): array
    {
        $done = [];
        foreach ($this->pending() as $index => $slug) {
            if (0 === $index) {
                $this->syncRegulatory($now);
            }
            $taskId = $this->tasks->begin(self::TASK_PREFIX.$slug, $now);
            $installer = $this->installer->from($this->cases->find($slug) ?? throw new \LogicException('A case listed is there.'));
            $lines = [self::line($installer->installTemplate(self::ACTOR, $now), 'Premier modèle')];
            if ($installer->hasYearTemplate()) {
                $lines[] = self::line($installer->installYearTemplate(self::ACTOR, $now), 'Second modèle');
            }
            $this->entityManager->clear();
            $this->tasks->finish($taskId, $now, implode("\n", $lines));
            $done[$slug] = $lines;
        }

        return $done;
    }

    /**
     * A case names its convention, which must be in the base first. Under the lock of `app:regulatory:sync`, which the
     * deployment script runs as soon as the site answers - so, beside this: the two would insert the same rows.
     */
    private function syncRegulatory(\DateTimeImmutable $now): void
    {
        $lock = $this->locks->createLock('command:app:regulatory:sync');
        $lock->acquire(true);
        try {
            $this->regulatory->run($now);
        } finally {
            $lock->release();
        }
        $this->entityManager->clear();
    }

    private static function line(?Dossier $installed, string $which): string
    {
        return null === $installed
            ? $which.' : déjà dans la bibliothèque, laissé tel quel'
            : \sprintf('%s : %s (dossier n° %d) installé', $which, $installed->getLibraryTitle(), $installed->getId());
    }
}
