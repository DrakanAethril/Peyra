<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Enum\Mission\MissionModule;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlProjection;

/**
 * The SQLite base of an archive: the Requêteur's projection and teaching schema (SqlDatabaseFile), less the tables of
 * what the person's scope leaves out - absent altogether, `sqlite_master` and the keys that named them included,
 * where the Requêteur creates them empty (step 6.4, rule 2).
 */
final readonly class TakeAwayBase
{
    public function __construct(private SqlProjection $projection)
    {
    }

    public function write(string $path, Dossier $dossier, TakeAwayScope $scope): void
    {
        $rows = $this->projection->rows($dossier);
        $kinds = array_keys(array_filter(['encaissement' => $scope->opens(MissionModule::Sales), 'decaissement' => $scope->opens(MissionModule::Purchases)]));
        $rows['reglement'] = array_values(array_filter($rows['reglement'], static fn (array $row): bool => \in_array($row['sens'], $kinds, true)));
        SqlDatabaseFile::fill($path, $rows, self::absent($scope));
    }

    /** @return list<string> the tables left out */
    public static function absent(TakeAwayScope $scope): array
    {
        $commerce = $scope->opens(MissionModule::Sales, MissionModule::Purchases);
        $kept = [
            'journal' => $scope->opens(MissionModule::Accounting),
            'ecriture' => $scope->opens(MissionModule::Accounting),
            'ligne_ecriture' => $scope->opens(MissionModule::Accounting),
            'article' => $commerce,
            'facture' => $scope->opens(MissionModule::Sales),
            'ligne_facture' => $scope->opens(MissionModule::Sales),
            'reglement' => $commerce,
            'mouvement_stock' => $scope->opens(MissionModule::Purchases),
            'salarie' => $scope->opens(MissionModule::Payroll),
            'bulletin' => $scope->opens(MissionModule::Payroll),
            'immobilisation' => $scope->opensAssets(),
        ];

        return array_keys(array_filter($kept, static fn (bool $keep): bool => !$keep));
    }
}
