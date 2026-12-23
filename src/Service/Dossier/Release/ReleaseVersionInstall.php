<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Enum\Audit\AuditAction;
use App\Repository\Dossier\DossierRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Shared\ReleaseTasks;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The corrected versions of Menuiserie Vasseur and Expertise Trois Rivières (step 12.4), installed in the common library
 * beside the ones production already had, once each. It replaces nothing: a class goes on with the dossiers it was
 * given, on the template it was given. Only the card of the earlier version is renamed, « … (ancienne version) », in the
 * transaction that installs the new one, and only when it is surely the original - made by Peyra's installation and
 * changed by nobody since, its trail says so. Changed, it is left as it is and the new one is « … (version corrigée) »;
 * renamed by an administrator, it keeps their name; deleted, nothing is installed. The report on the task says which.
 * Alvéole Ingénierie is not here: its templates are the same since production installed them.
 *
 * One `ReleaseTask` per template: done, a corrected version somebody deleted since is not brought back.
 */
final readonly class ReleaseVersionInstall
{
    public const string TASK_PREFIX = 'corrected-version-';

    public const string FORMER = ' (ancienne version)';
    public const string CORRECTED = ' (version corrigée)';

    /** @param list<string> $changed the cases whose templates changed since production installed them, beside the demonstration */
    public function __construct(
        private DemoInstaller $installer,
        private DossierSource $demonstration,
        private DossierCases $cases,
        private DossierRepository $dossiers,
        private DeliveredTemplates $templates,
        private ReleaseCaseInstall $caseInstall,
        private ReleaseTasks $tasks,
        private AuditTrail $auditTrail,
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
            $key = $installer->deliveryKey($year);
            $taskId = $this->tasks->begin(self::TASK_PREFIX.$key, $now);
            if (null !== $installer->findDelivered($year)) {
                // Installed by this version of Peyra from the start, or by a run stopped before it could say so.
                $line = \sprintf('%s : à jour', $installer->titleOf($year));
            } else {
                if (0 === $index) {
                    $this->caseInstall->syncRegulatory($now);
                }
                $line = $this->install($installer, $year, $now);
            }
            $this->entityManager->clear();
            $this->tasks->finish($taskId, $now, $line);
            $done[] = $line;
        }

        return $done;
    }

    private function install(DemoInstaller $installer, bool $year, \DateTimeImmutable $now): string
    {
        $title = $installer->titleOf($year) ?? throw new \LogicException('A pending template has its title.');
        $originals = $this->templates->unmarked($installer, $year);
        if ([] === $originals) {
            return \sprintf('%s : aucun modèle d’origine dans la bibliothèque commune (supprimé, ou jamais installé) ; rien n’est installé', $title);
        }
        $bearers = array_values(array_filter($this->dossiers->findCommonTemplates(), static fn (Dossier $one): bool => $one->getLibraryTitle() === $title));
        $original = $originals[0];
        if ([$original] === $bearers && 1 === \count($originals) && !$this->templates->isTouched($original)) {
            return $this->replaceCard($installer, $year, $title, (int) $original->getId(), $now);
        }
        $installed = $installer->installBeside($year, [] === $bearers ? null : $title.self::CORRECTED, DeliveredTemplates::ACTOR, $now, static function (): void {});

        return [] === $bearers
            ? \sprintf('%s : version corrigée installée (dossier n° %d) ; le modèle d’origine, renommé depuis par un administrateur, garde son nom', $title, $installed->getId())
            : \sprintf('%s : DOUTE, le modèle de ce nom n’est plus sûrement celui d’origine (modifié, ou plusieurs du même nom) : il n’est pas renommé ; version corrigée installée sous le nom « %s » (dossier n° %d)', $title, $installed->getLibraryTitle(), $installed->getId());
    }

    /** The corrected version under the title, the original's card renamed: one transaction, both or neither. */
    private function replaceCard(DemoInstaller $installer, bool $year, string $title, int $originalId, \DateTimeImmutable $now): string
    {
        $former = $title.self::FORMER;
        $installed = $installer->installBeside($year, null, DeliveredTemplates::ACTOR, $now, function () use ($originalId, $title, $former): void {
            // Read again under a lock: the installation took minutes, during which an administrator may have been there.
            $original = $this->entityManager->find(Dossier::class, $originalId, LockMode::PESSIMISTIC_WRITE);
            if ($title !== $original?->getLibraryTitle()) {
                throw new \RuntimeException('Le modèle d’origine a changé pendant l’installation : rien n’est gardé, elle sera reprise.');
            }
            $original->describeInLibrary($former, $original->getLibraryDescription(), $original->getLibraryLevel(), $original->getLibraryProcesses());
            $this->auditTrail->inDossier($original, AuditAction::TemplateCardChanged, DeliveredTemplates::ACTOR, \sprintf('Modèle renommé « %s » : la version corrigée est installée à côté', $former), ['title' => $former]);
        });

        return \sprintf('%s : version corrigée installée (dossier n° %d) ; l’ancienne (dossier n° %d) s’appelle désormais « %s »', $title, $installed->getId(), $originalId, $former);
    }

    /** @return list<array{DemoInstaller, bool}> each pending template: its source's installer, and whether it is the year's */
    private function pendingTemplates(): array
    {
        $pending = [];
        $sources = [$this->demonstration, ...array_map(fn (string $slug): DossierSource => $this->cases->find($slug) ?? throw new \LogicException('The case '.$slug.' is shipped.'), $this->changed)];
        foreach ($sources as $source) {
            $installer = $this->installer->from($source);
            foreach ([false, true] as $year) {
                if (null !== $installer->titleOf($year) && true !== $this->tasks->find(self::TASK_PREFIX.$installer->deliveryKey($year))?->isDone()) {
                    $pending[] = [$installer, $year];
                }
            }
        }

        return $pending;
    }
}
