<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Enum\Dossier\DossierBuildState;

/**
 * The recap « Publier » shows before the teacher attests (conception § 17.5.7) - on the screen, and as the answer of
 * `dossier_publish` in `dryRun`: the check's last result, the plausibility report, the names written in the template to
 * read again for anything real, the pièces not printed at this moment (15.R: published without them, the template can no
 * longer have them printed, so the attestation has then a third sentence), and whether it may be published now.
 */
final readonly class BuildPublication
{
    public const string REVIEWED = 'J’ai relu le dossier, ses pièces et ses corrigés';
    /** The line of the check that names the pièces not printed when it was run. */
    public const string PIECES = 'PIECES';
    public const string NO_REAL_DATA = 'Il ne contient aucune donnée réelle (personne, entreprise, coordonnée)';

    /**
     * @param array<array-key, mixed>|null $check     DossierBuild::$lastCheck
     * @param array<array-key, mixed>|null $report    DossierBuild::$lastReport
     * @param list<string>                 $thirdParties « code name »
     * @param list<string>                 $employees    « number name »
     * @param list<string>                 $unprinted    the numbers of the pièces not printed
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
        public array $unprinted = [],
    ) {
    }

    /** @return list<string> the questions the teacher answers: two, three when pièces are missing */
    public function attestation(): array
    {
        return [self::REVIEWED, self::NO_REAL_DATA, ...([] === $this->unprinted ? [] : [$this->withoutPieces()])];
    }

    public function withoutPieces(): string
    {
        return self::without($this->unprinted);
    }

    /** @param list<string> $numbers */
    public static function without(array $numbers): string
    {
        return 'Je publie ce modèle sans '.self::named($numbers);
    }

    /**
     * « 7 pièces non imprimées (A-1, A-2, A-3, A-4, A-5 et 2 autres) ».
     *
     * @param list<string> $numbers
     */
    public static function named(array $numbers): string
    {
        $more = \count($numbers) - 5;

        return \sprintf('%d %s (%s%s)', \count($numbers), 1 === \count($numbers) ? 'pièce non imprimée' : 'pièces non imprimées', implode(', ', \array_slice($numbers, 0, 5)), $more > 0 ? \sprintf(' et %d %s', $more, 1 === $more ? 'autre' : 'autres') : '');
    }
}
