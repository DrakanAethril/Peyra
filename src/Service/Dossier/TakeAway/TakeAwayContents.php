<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Enum\Mission\MissionModule;

/** What the screen says an archive holds, for this person: a module left out is not named (step 6.4, rule 2). */
final class TakeAwayContents
{
    /** @return list<array{place: string, what: string}> */
    public static function of(TakeAwayScope $scope): array
    {
        $states = [
            ...($scope->opens(MissionModule::Accounting) ? ['journaux, grand livre, balances et balance âgée'] : []),
            ...($scope->opens(MissionModule::Sales, MissionModule::Purchases) ? ['échéanciers'] : []),
            ...($scope->opens(MissionModule::Closing) ? ['bilan, compte de résultat et soldes intermédiaires de gestion'] : []),
            ...($scope->opensAssets() ? ['immobilisations'] : []),
            ...($scope->opens(MissionModule::Payroll) ? ['livre de paie'] : []),
            ...($scope->opensEReporting() ? ['tickets Z et e-reporting transmis, s’il y en a'] : []),
        ];

        return array_values(array_filter([
            ['place' => 'LISEZ-MOI.txt', 'what' => 'Ce que contient l’archive, et l’heure à laquelle les données ont été lues.'],
            ['place' => 'index.html', 'what' => 'Le dossier à consulter dans un navigateur, sans connexion. Le dossier peyra/ contient ses fichiers.'],
            ['place' => 'base/', 'what' => 'La base de données du dossier (SQLite), celle du requêteur SQL.'],
            $scope->opens(MissionModule::Closing) ? ['place' => 'fec/', 'what' => 'Le fichier des écritures comptables de chaque exercice.'] : null,
            [] === $states ? null : ['place' => 'etats/', 'what' => ucfirst(implode(' ; ', $states)).' : en PDF, et en tableur quand il existe.'],
            $scope->opens(MissionModule::Payroll) ? ['place' => 'paie/', 'what' => 'Les bulletins de paie validés ; dans paie/DSN/, les dépôts acceptés du portail social simulé, s’il y en a.'] : null,
            $scope->opens(MissionModule::Sales) ? ['place' => 'ventes/', 'what' => 'Les factures émises.'] : null,
            $scope->opens(MissionModule::Documents) ? ['place' => 'pieces/', 'what' => 'Les pièces reçues.'] : null,
            ['place' => 'requetes/', 'what' => 'Les requêtes SQL enregistrées dans le dossier.'],
            ['place' => 'piste-audit.xlsx', 'what' => 'La piste d’audit.'],
            ['place' => 'manifeste.json', 'what' => 'La liste des fichiers, avec leur taille et leur empreinte SHA-256.'],
        ]));
    }
}
