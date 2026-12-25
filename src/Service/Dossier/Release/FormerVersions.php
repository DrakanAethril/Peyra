<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierKind;
use App\Service\Shared\ReleaseTasks;
use Doctrine\DBAL\Connection;

/**
 * What came from the former versions of the delivered templates (step 9D.P), read and never guessed. A former version is
 * a template Peyra's installation made, its trail says so (DeliveredTemplates), and that bears no delivery key, or bears an
 * earlier version's (step 14.3); or one an administrator deleted since, whose trail remains, when that trail names an
 * earlier version or, for a company still in its first, when it was installed before the present one was. What was made from
 * it is what names it, by a key of the base or by the trail when the base forgot (a template deleted leaves its copies
 * without their link): its copies, and theirs, whoever made them; its distributions; its missions.
 *
 * What may come from one without anything proving it is a doubt: said, and kept.
 */
final class FormerVersions
{
    /** @var array<int, int> the dossier each was copied from, by number */
    private array $parents = [];

    /** @var array<int, list<int>> the dossiers a mission's answer keys were copied from */
    private array $missionSources = [];

    /** @var array<int, int> the template each distribution was launched from */
    private array $launched = [];

    public function __construct(
        private ReleaseVersionInstall $versions,
        private readonly DeliveredTemplates $templates,
        private readonly ReleaseTasks $tasks,
        private readonly Connection $connection,
    ) {
    }

    /** The same, for the templates that installation is of: a reader of its own. */
    public function of(ReleaseVersionInstall $versions): self
    {
        $of = clone $this;
        $of->versions = $versions;

        return $of;
    }

    /** @return list<FormerVersion> one per template that has a former version somewhere, in the order of the library */
    public function read(): array
    {
        return $this->survey()[0];
    }

    /**
     * What may come from a former version and is kept, for want of a proof.
     *
     * @return list<string> in French
     */
    public function doubts(): array
    {
        return $this->survey()[1];
    }

    /** @return array{list<FormerVersion>, list<string>} */
    private function survey(): array
    {
        $this->readTrail();
        $dossiers = $this->dossiers();
        $of = [];      // the former version a delivered template is, by its number
        $unsure = [];  // a delivered template deleted since, of a version nothing tells
        $versions = [];
        $companies = [];
        foreach ($this->versions->versioned() as [$installer, $year]) {
            $key = $installer->deliveryKey($year);
            $live = array_map(static fn (Dossier $one): int => (int) $one->getId(), $this->templates->former($installer, $year));
            $versions[$key] = [$installer, $year, $live];
            $companies[$installer->company()->getSiren()] = true;
            foreach ($live as $id) {
                $of[$id] = $key;
            }
            foreach ($this->templates->installed($installer, $year) as $id => ['at' => $at, 'delivered' => $delivered]) {
                // One deleted since; what the present version left when it was is nobody's to take.
                if (!isset($dossiers[$id]) && $delivered !== $key) {
                    if ($installer->version() > 1 || $this->wasFormer($installer->templateKey($year), $at)) {
                        $of[$id] = $key;
                    } else {
                        $unsure[$id] = $installer->titleOf($year);
                    }
                }
            }
        }

        // Each dossier's family: the version its chain of copies goes back to.
        $family = $doubted = [];
        foreach ($dossiers as $id => $dossier) {
            $origin = $this->origin($id);
            if (null !== $dossier['delivered_as'] || $origin === $id) {
                continue;
            }
            if (isset($of[$origin])) {
                $family[$id] = $of[$origin];
            } elseif (isset($unsure[$origin])) {
                $doubted[$id] = $origin;
            }
        }

        $doubts = [];
        $distributions = $handedOut = $given = [];
        foreach ($this->connection->fetchAllAssociative('SELECT d.id, d.template_id, d.title, c.dossier_id FROM distribution d LEFT JOIN distribution_copy c ON c.distribution_id = d.id ORDER BY d.id, c.id') as $row) {
            $id = self::int($row['id']);
            $template = self::int($row['template_id'] ?? $this->launched[$id] ?? 0);
            $key = $this->keyOf($template, $of);
            if (null !== $key) {
                $distributions[$key][$id] = $id;
                if (null !== $row['dossier_id']) {
                    $handedOut[$key][self::int($row['dossier_id'])] = self::int($row['dossier_id']);
                }
            } elseif (0 === $template || isset($unsure[$this->origin($template)])) {
                $doubts['d'.$id] = \sprintf('Distribution n° %d « %s » : gardée, %s', $id, self::text($row['title']), self::why($unsure[$this->origin($template)] ?? null));
            }
            $given[$id] = $template;
        }
        $missions = [];
        foreach ($this->connection->fetchAllAssociative('SELECT m.id, m.template_id, m.title, a.distribution_id FROM mission m LEFT JOIN mission_assignment a ON a.mission_id = m.id ORDER BY m.id') as $row) {
            $id = self::int($row['id']);
            // Its template; deleted, what its answer key was copied from, or what it was given with.
            $sources = null !== $row['template_id'] ? [self::int($row['template_id'])] : array_values(array_filter([...$this->missionSources[$id] ?? [], $given[self::int($row['distribution_id'] ?? 0)] ?? 0]));
            $keys = array_values(array_filter(array_map(fn (int $source): ?string => $this->keyOf($source, $of), $sources)));
            $old = array_values(array_filter(array_map(fn (int $source): ?string => $unsure[$this->origin($source)] ?? null, $sources)));
            if ([] !== $keys && \count($keys) === \count($sources)) {
                $missions[$keys[0]][$id] = $id;
                unset($doubts['m'.$id]);
            } elseif (([] === $sources || [] !== $old || [] !== $keys) && !\in_array($id, array_merge(...array_values($missions)), true)) {
                $doubts['m'.$id] = \sprintf('Mission n° %d « %s » : gardée, %s', $id, self::text($row['title']), self::why($old[0] ?? null));
            }
        }

        $found = [];
        foreach ($versions as $key => [$installer, $year, $live]) {
            $ofKind = static fn (string ...$kinds): array => array_values(array_filter(array_keys($family, $key, true), static fn (int $id): bool => \in_array($dossiers[$id]['kind'], $kinds, true)));
            $made = array_values($handedOut[$key] ?? []);
            $found[] = new FormerVersion(
                $key,
                (string) $installer->titleOf($year),
                $installer->findDelivered($year)?->getId(),
                $live,
                $ofKind(DossierKind::Template->value),
                array_values($distributions[$key] ?? []),
                $made,
                array_values(array_diff($ofKind(DossierKind::Student->value, DossierKind::Group->value, DossierKind::AnswerKey->value), $made)),
                array_values($missions[$key] ?? []),
            );
        }
        foreach ($dossiers as $id => $dossier) {
            $what = \sprintf('%s n° %d « %s »', DossierKind::from($dossier['kind'])->label(), $id, $dossier['title']);
            if (isset($doubted[$id])) {
                $doubts[] = $what.' : gardé, '.self::why($unsure[$doubted[$id]]);
            } elseif (DossierKind::Template->value === $dossier['kind'] && $dossier['common'] && null === $dossier['delivered_as'] && !isset($of[$id]) && isset($companies[$dossier['siren']])) {
                $doubts[] = $what.' : gardé, modèle commun de la même société que Peyra n’a pas installé';
            }
        }

        return [$found, array_values($doubts)];
    }

    /**
     * Whether a delivered template deleted since was a former version, for a company in its first version, whose trail does
     * not say it (step 14.3 began writing it): installed before the present one was put beside it,
     * and not one of before the reset of December 2026, which had already replaced those.
     */
    private function wasFormer(string $key, \DateTimeImmutable $at): bool
    {
        $present = $this->tasks->find(ReleaseVersionInstall::TASK_PREFIX.$key);
        $reset = $this->tasks->find(ReleaseDossierReset::TASK);

        return null !== $present && $at < $present->getStartedAt() && !str_ends_with($present->getReport() ?? '', ReleaseVersionInstall::UP_TO_DATE)
            && (null === $reset || $at >= $reset->getStartedAt());
    }

    /**
     * @param array<int, string> $of
     */
    private function keyOf(int $dossier, array $of): ?string
    {
        return $of[$this->origin($dossier)] ?? null;
    }

    /** The first dossier of the chain of copies this one ends, itself when it was copied from none. */
    private function origin(int $id): int
    {
        for ($seen = []; isset($this->parents[$id]) && !isset($seen[$id]); $id = $this->parents[$id]) {
            $seen[$id] = true;
        }

        return $id;
    }

    private function readTrail(): void
    {
        $this->parents = $this->missionSources = $this->launched = [];
        $lines = $this->connection->executeQuery('SELECT action, subject_id, dossier_id, details FROM audit_event WHERE action IN (?, ?, ?) ORDER BY id', [
            AuditAction::DossierCreated->value, AuditAction::ExamUnfrozen->value, AuditAction::DistributionLaunched->value,
        ]);
        foreach ($lines->iterateAssociative() as $line) {
            $details = json_decode(self::text($line['details']), true);
            $details = \is_array($details) ? $details : [];
            if (AuditAction::DistributionLaunched->value === $line['action']) {
                $this->launched[self::int($line['subject_id'])] = self::int($details['template'] ?? 0);
                continue;
            }
            $source = self::int($details['source'] ?? $details['original'] ?? 0);
            if ($source > 0) {
                $this->parents[self::int($line['dossier_id'])] = $source;
                if (isset($details['mission'])) {
                    $this->missionSources[self::int($details['mission'])][] = $source;
                }
            }
        }
    }

    /**
     * Every dossier but those another row holds and takes along - a restore point's, a deposit's, an answer key's; a link the base still has is
     * read there rather than in the trail.
     *
     * @return array<int, array{kind: string, common: bool, delivered_as: ?string, siren: string, title: string}>
     */
    private function dossiers(): array
    {
        $dossiers = [];
        foreach ($this->connection->executeQuery('SELECT id, kind, owner_id, delivered_as, source_template_id, SUBSTRING(company_siret, 1, 9) AS company_siren, COALESCE(library_title, company_denomination) AS title FROM dossier d WHERE kind NOT IN (?, ?) AND NOT EXISTS (SELECT 1 FROM mission_answer_key k WHERE k.dossier_id = d.id) ORDER BY id', [DossierKind::Snapshot->value, DossierKind::SageDeposit->value])->iterateAssociative() as $row) {
            $id = self::int($row['id']);
            if (null !== $row['source_template_id']) {
                $this->parents[$id] = self::int($row['source_template_id']);
            }
            $dossiers[$id] = [
                'kind' => self::text($row['kind']),
                'common' => null === $row['owner_id'],
                'delivered_as' => null === $row['delivered_as'] ? null : self::text($row['delivered_as']),
                'siren' => self::text($row['company_siren']),
                'title' => self::text($row['title']),
            ];
        }

        return $dossiers;
    }

    private static function why(?string $title): string
    {
        return null === $title ? 'rien ne dit de quel modèle, supprimé depuis, elle venait' : \sprintf('d’une version de « %s » supprimée depuis, dont rien ne dit si c’est l’ancienne', $title);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
