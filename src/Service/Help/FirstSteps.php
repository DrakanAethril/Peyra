<?php

declare(strict_types=1);

namespace App\Service\Help;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\DossierKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The « Premiers pas » path of the teacher's home (step 7.8): six gestures, each with its article,
 * ticked by reading the facts - a class with students, a template of one's own, a distribution, a
 * mission, a recorded corrigé, a published correction - and never by anything stored. The only thing
 * kept is the teacher's choice to hide the path (User::$firstStepsHiddenAt).
 */
final readonly class FirstSteps
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    /**
     * @param bool $classWithStudents the year has a class that holds students (the class board's reading)
     *
     * @return list<array{label: string, slug: string, done: bool}>
     */
    public function of(User $teacher, bool $classWithStudents): array
    {
        return [
            ['label' => 'Une classe avec ses étudiants', 'slug' => 'classes', 'done' => $classWithStudents],
            ['label' => 'Un dossier modèle', 'slug' => 'premier-dossier-modele', 'done' => $this->exists(Dossier::class, 'e.kind = :kind AND e.owner = :me AND e.importing = false', ['kind' => DossierKind::Template, 'me' => $teacher])],
            ['label' => 'Une distribution à la classe', 'slug' => 'distribuer', 'done' => $this->exists(Distribution::class, 'e.author = :me', ['me' => $teacher])],
            ['label' => 'Une mission', 'slug' => 'premiere-mission', 'done' => $this->exists(Mission::class, 'e.author = :me', ['me' => $teacher])],
            ['label' => 'Le corrigé de la mission', 'slug' => 'corrige-et-tolerances', 'done' => $this->exists(MissionAnswerKey::class, 'e.recordedAt IS NOT NULL AND e.recordedBy = :me', ['me' => $teacher])],
            ['label' => 'Une correction publiée', 'slug' => 'correction-par-comparaison', 'done' => $this->exists(MissionAssignment::class, 'e.correctionPublishedAt IS NOT NULL AND e.givenBy = :me', ['me' => $teacher])],
        ];
    }

    /**
     * @param class-string         $entity
     * @param array<string, mixed> $parameters
     */
    private function exists(string $entity, string $where, array $parameters): bool
    {
        $found = $this->entities->createQuery(\sprintf('SELECT e.id FROM %s e WHERE %s', $entity, $where))
            ->setParameters($parameters)
            ->setMaxResults(1)
            ->getResult();

        return [] !== $found;
    }
}
