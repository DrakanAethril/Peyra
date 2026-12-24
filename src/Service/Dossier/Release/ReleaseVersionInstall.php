<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Shared\ReleaseTasks;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The present versions of Menuiserie Vasseur and Expertise Trois Rivières (step 12.4), installed in the common library of
 * a production that has a former one, once each: FormerVersionDeletion, which the entrypoint runs next, then deletes the
 * former one with what was made from it (step 9D.P: a delivered template is replaced, never kept beside the new one). A
 * production already past 2026.12.23.5 has them; one restored from before still needs them here, or its missions would be
 * installed on the former templates. A template deleted from the library since is not brought back. Alvéole Ingénierie is
 * not here: its templates are the same since production installed them; nor Auberge des Hautes-Fourmes and Le Panier
 * des Sucs, which have no former one.
 *
 * One `ReleaseTask` per template: done, a present version somebody deleted since is not brought back either.
 */
final readonly class ReleaseVersionInstall
{
    public const string TASK_PREFIX = 'corrected-version-';

    /** How the report ends of a template this version of Peyra had installed already: no former one was there. */
    public const string UP_TO_DATE = ' : à jour';

    /** @param list<string> $changed the cases whose templates changed since production installed them, beside the demonstration */
    public function __construct(
        private DemoInstaller $installer,
        private DossierSource $demonstration,
        private DossierCases $cases,
        private DeliveredTemplates $templates,
        private ReleaseCaseInstall $caseInstall,
        private ReleaseTasks $tasks,
        private EntityManagerInterface $entityManager,
        private array $changed = ['trois-rivieres'],
    ) {
    }

    /** @return list<string> the templates whose task is not done, by delivery key */
    public function pending(): array
    {
        return array_map(static fn (array $one): string => $one[0]->deliveryKey($one[1]), $this->pendingTemplates());
    }

    /**
     * Installs each pending version, in turn; a failure stops there, those before it done.
     *
     * @return list<string> what was done with each
     */
    public function run(\DateTimeImmutable $now): array
    {
        $done = [];
        foreach ($this->pendingTemplates() as $index => [$installer, $year]) {
            $title = $installer->titleOf($year) ?? throw new \LogicException('A pending template has its title.');
            $taskId = $this->tasks->begin(self::TASK_PREFIX.$installer->deliveryKey($year), $now);
            if (null !== $installer->findDelivered($year)) {
                // Installed by this version of Peyra from the start, or by a run stopped before it could say so.
                $line = $title.self::UP_TO_DATE;
            } else {
                if (0 === $index) {
                    $this->caseInstall->syncRegulatory($now);
                }
                $line = $this->install($installer, $year, $title, $now);
            }
            $this->entityManager->clear();
            $this->tasks->finish($taskId, $now, $line);
            $done[] = $line;
        }

        return $done;
    }

    /** @return list<array{DemoInstaller, bool}> each template that has a former version somewhere: its source's installer, and whether it is the year's */
    public function versioned(): array
    {
        $versioned = [];
        foreach ([$this->demonstration, ...array_map(fn (string $slug): DossierSource => $this->cases->find($slug) ?? throw new \LogicException('The case '.$slug.' is shipped.'), $this->changed)] as $source) {
            $installer = $this->installer->from($source);
            foreach ([false, true] as $year) {
                if (null !== $installer->titleOf($year)) {
                    $versioned[] = [$installer, $year];
                }
            }
        }

        return $versioned;
    }

    private function install(DemoInstaller $installer, bool $year, string $title, \DateTimeImmutable $now): string
    {
        $former = array_map(static fn (Dossier $one): string => 'n° '.$one->getId(), $this->templates->unmarked($installer, $year));
        if ([] === $former) {
            return \sprintf('%s : aucun modèle d’origine dans la bibliothèque commune (supprimé, ou jamais installé) ; rien n’est installé', $title);
        }
        $installed = $installer->installAgain($year, DeliveredTemplates::ACTOR, $now);

        return \sprintf('%s : nouvelle version installée (dossier n° %d) ; l’ancienne (dossier %s) est effacée ensuite', $title, $installed->getId(), implode(', ', $former));
    }

    /** @return list<array{DemoInstaller, bool}> */
    private function pendingTemplates(): array
    {
        return array_values(array_filter($this->versioned(), fn (array $one): bool => true !== $this->tasks->find(self::TASK_PREFIX.$one[0]->deliveryKey($one[1]))?->isDone()));
    }
}
