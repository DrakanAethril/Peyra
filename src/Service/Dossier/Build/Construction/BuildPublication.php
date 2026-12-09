<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Enum\Dossier\DossierBuildState;

/**
 * The recap « Publier » shows before the teacher attests (conception § 17.5.7) - on the screen, and as the answer of
 * `dossier_publish` in `dryRun`: the check's last result, the plausibility report, the names written in the template to
 * read again for anything real, and whether the construction may be published now.
 */
final readonly class BuildPublication
{
    public const string REVIEWED = 'J’ai relu le dossier, ses pièces et ses corrigés';
    public const string NO_REAL_DATA = 'Il ne contient aucune donnée réelle (personne, entreprise, coordonnée)';

    /**
     * @param array<array-key, mixed>|null $check     DossierBuild::$lastCheck
     * @param array<array-key, mixed>|null $report    DossierBuild::$lastReport
     * @param list<string>                 $thirdParties « code name »
     * @param list<string>                 $employees    « number name »
     */
    public function __construct(
        public int $templateId,
        public string $title,
        public DossierBuildState $state,
        public ?array $check,
        public ?array $report,
        public string $company,
        public array $thirdParties,
        public array $employees,
        public bool $publishable,
    ) {
    }

    /** @return list<string> the two questions the teacher answers */
    public static function attestation(): array
    {
        return [self::REVIEWED, self::NO_REAL_DATA];
    }
}
