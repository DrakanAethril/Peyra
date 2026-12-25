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
 * installed on the former templates. A template deleted from the library since is not brought back.
 *
 * replacing() is the same work for the companies whose templates a later release replaces (step 14.3, TemplateReplacement),
 * each version under a task of its own.
 *
 * One `ReleaseTask` per template: done, a present version somebody deleted since is not brought back either.
 */
final readonly class ReleaseVersionInstall
{
    public const string TASK_PREFIX = 'corrected-version-';

    /** Before the delivery key, version included: a later version is another task. */
    public const string REPLACEMENT_PREFIX = 'replaced-version-';

    /** How the report ends of a template this version of Peyra had installed already: no former one was there. */
    public const string UP_TO_DATE = ' : à jour';

    /**
     * @param list<string>      $changed  the cases whose templates step 12.4 changed, beside the demonstration
     * @param list<string>|null $replaced the sources whose templates this release replaces (replacing()); null: step 12.4's
     */
    public function __construct(
        private DemoInstaller $installer,
        private DossierSource $demonstration,
        private DossierCases $cases,
        private DeliveredTemplates $templates,
        private ReleaseCaseInstall $caseInstall,
        private ReleaseTasks $tasks,
        private EntityManagerInterface $entityManager,
        private array $changed = ['trois-rivieres'],
        private ?array $replaced = null,
    ) {
    }

    /** @param list<string> $slugs the sources whose templates are replaced, the demonstration's among them if it is */
    public function replacing(array $slugs): self
    {
        return clone($this, ['replaced' => $slugs]);
    }

    /** @return list<string> the templates whose task is not done, by key */
    public function pending(): array
    {
        return array_map(static fn (array $one): string => $one[0]->templateKey($one[1]), $this->pendingTemplates());
    }

    /**
     * Installs each pending version, in turn; a failure stops there, those before it done.
     *
     * @return list<string> what was done with each
     */
    public function run(\DateTimeImmutable $now): array
    {
        $done = [];
        $synced = false;
        foreach ($this->pendingTemplates() as [$installer, $year]) {
            $title = $installer->titleOf($year) ?? throw new \LogicException('A pending template has its title.');
            $taskId = $this->tasks->begin($this->taskOf($installer, $year), $now);
            if (null !== $installer->findDelivered($year)) {
                // Installed by this version of Peyra from the start, or by a run stopped before it could say so.
                $line = $title.self::UP_TO_DATE;
            } else {
                if (!$synced) {
                    $this->caseInstall->syncRegulatory($now);
                    $synced = true;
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
        foreach ($this->replaced ?? [$this->demonstration->slug(), ...$this->changed] as $slug) {
            $source = $slug === $this->demonstration->slug() ? $this->demonstration : ($this->cases->find($slug) ?? throw new \LogicException('The case '.$slug.' is shipped.'));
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
        $former = array_map(static fn (Dossier $one): string => 'n° '.$one->getId(), $this->templates->former($installer, $year));
        if ([] === $former) {
            return \sprintf('%s : aucun modèle d’origine dans la bibliothèque commune (supprimé, ou jamais installé) ; rien n’est installé', $title);
        }
        $installed = $installer->installAgain($year, DeliveredTemplates::ACTOR, $now);

        return \sprintf('%s : nouvelle version installée (dossier n° %d) ; l’ancienne (dossier %s) est effacée ensuite', $title, $installed->getId(), implode(', ', $former));
    }

    /** @return list<array{DemoInstaller, bool}> */
    private function pendingTemplates(): array
    {
        return array_values(array_filter($this->versioned(), fn (array $one): bool => true !== $this->tasks->find($this->taskOf(...$one))?->isDone()));
    }

    private function taskOf(DemoInstaller $installer, bool $year): string
    {
        return null === $this->replaced ? self::TASK_PREFIX.$installer->templateKey($year) : self::REPLACEMENT_PREFIX.$installer->deliveryKey($year);
    }
}
