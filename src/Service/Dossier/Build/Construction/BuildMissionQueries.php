<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\DossierContext;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueryFailed;

/**
 * The SQL of the `queries` gestures of missions, run on the template's pedagogical base before anything is written (the
 * validator reads no database, step 10.9): read by the construction (DossierBuilds) and by the connector's
 * `mission_create` / `mission_update` (BuiltMissions, step 10.16b).
 */
final readonly class BuildMissionQueries
{
    public function __construct(private DossierContext $context, private SqlDatabaseFile $databases)
    {
    }

    /** The first query of the missions' gestures the template's pedagogical base does not run, refused; else null. */
    public function unrunnable(Dossier $template, MissionsChunk $chunk, string $label): ?BuildRefusal
    {
        $queries = [];
        foreach ($chunk->missions as $i => $mission) {
            foreach (['setup' => $mission->setup, 'answer' => $mission->answer] as $part => $gestures) {
                foreach ($gestures as $j => $gesture) {
                    if (BuildGestureKind::Queries === $gesture->kind) {
                        foreach ($gesture->data->table('queries') as $task => $sql) {
                            $queries[\sprintf('missions[%d].%s[%d].queries.%s', $i, $part, $j, $task)] = \is_string($sql) ? $sql : '';
                        }
                    }
                }
            }
        }
        if ([] === $queries) {
            return null;
        }
        $path = $this->context->within($template, fn (): string => $this->databases->write($template));
        try {
            foreach ($queries as $at => $sql) {
                try {
                    SqlDatabaseFile::run($path, $sql);
                } catch (SqlQueryFailed $failed) {
                    return new BuildRefusal($label, $at, BuildRefusalCode::MissionQuery, 'La requête ne s’exécute pas sur la base pédagogique du modèle : '.$failed->getMessage(), 'Écris la requête sur les tables de la base pédagogique (compte, journal, tiers, ecriture, ligne_ecriture, facture…), essaie-la dans l’outil SQL du modèle, puis renvoie le morceau entier.');
                }
            }
        } finally {
            @unlink($path);
        }

        return null;
    }
}
