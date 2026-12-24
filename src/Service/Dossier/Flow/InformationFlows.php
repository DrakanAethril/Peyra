<?php

declare(strict_types=1);

namespace App\Service\Dossier\Flow;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\EntryState;
use App\Repository\Dossier\ExerciseRepository;
use App\Security\Voter\DossierRightVoter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The flows of information of a dossier (lot 5, step 5.7, P7 « schéma des flux d'information »):
 * where the entries of the exercise of the dossier's date come from - each module that asks the
 * accounting engine through AccountingGateway, the keyboard entry, the à-nouveaux, the reversals -
 * with how many of each, and what reads the books. One aggregate query; the screen draws the schema.
 */
final readonly class InformationFlows
{
    /** What reads the books, in the order the schema draws it: label and the screen it leads to. */
    public const array OUTPUTS = [
        ['Éditions', 'balance, grand livre, journaux', 'app_accounting_edition_trial_balance'],
        ['États financiers', 'bilan, compte de résultat, SIG', 'app_closing_statements'],
        ['Déclarations de TVA', 'préparation, CA3, portail fiscal', 'app_tax_vat', DossierRightVoter::TAX_READ],
        ['Pilotage', 'analytique, analyse, tableau de bord', 'app_indicators', DossierRightVoter::ANALYTICS_READ],
        ['FEC', 'fichier des écritures comptables', 'app_closing_fec'],
        ['Requêteur SQL', 'base SQLite du dossier', 'app_sql_lab'],
    ];

    public function __construct(private EntityManagerInterface $entityManager, private ExerciseRepository $exercises)
    {
    }

    /** @return array{exercise: ?string, sources: list<array{label: string, detail: string, count: int, validated: int}>, total: int, validated: int} */
    public function read(Dossier $dossier): array
    {
        $exercise = $this->exercises->findAt($dossier, $dossier->getDossierDate());
        $counts = [];
        if (null !== $exercise) {
            foreach (self::arrays($this->entityManager->createQueryBuilder()
                ->select('e.origin AS origin', 'e.source AS source', 'e.state AS state', 'COUNT(e.id) AS entries')
                ->from(Entry::class, 'e')
                ->where('e.exercise = :exercise')
                ->setParameter('exercise', $exercise)
                ->groupBy('e.origin', 'e.source', 'e.state')
                ->getQuery()->getScalarResult()) as $row) {
                $origin = self::value($row['origin'] ?? null);
                $key = EntryOrigin::Proposal->value === $origin ? 'module:'.self::value($row['source'] ?? null) : 'origin:'.$origin;
                $count = (int) (is_numeric($row['entries'] ?? null) ? $row['entries'] : 0);
                $counts[$key]['count'] = ($counts[$key]['count'] ?? 0) + $count;
                $counts[$key]['validated'] = ($counts[$key]['validated'] ?? 0) + (EntryState::Validated->value === self::value($row['state'] ?? null) ? $count : 0);
            }
        }

        $sources = [];
        foreach (AccountingModule::cases() as $module) {
            $sources[] = self::source($module->label(), 'proposées par le module', $counts['module:'.$module->value] ?? null);
        }
        $sources[] = self::source('Saisie au clavier', 'grille, saisie guidée, modèles', $counts['origin:'.EntryOrigin::Manual->value] ?? null);
        $sources[] = self::source('À-nouveaux', 'ouverture de l’exercice', $counts['origin:'.EntryOrigin::Opening->value] ?? null);
        $sources[] = self::source('Contrepassations', 'écritures validées annulées', $counts['origin:'.EntryOrigin::Reversal->value] ?? null);

        return [
            'exercise' => $exercise?->getCode(),
            'sources' => $sources,
            'total' => array_sum(array_column($sources, 'count')),
            'validated' => array_sum(array_column($sources, 'validated')),
        ];
    }

    /**
     * @param array{count?: int, validated?: int}|null $counts
     *
     * @return array{label: string, detail: string, count: int, validated: int}
     */
    private static function source(string $label, string $detail, ?array $counts): array
    {
        return ['label' => $label, 'detail' => $detail, 'count' => $counts['count'] ?? 0, 'validated' => $counts['validated'] ?? 0];
    }

    private static function value(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (\is_scalar($value) ? (string) $value : '');
    }

    /**
     * The rows of a scalar result, each an array.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function arrays(mixed $rows): array
    {
        $arrays = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row)) {
                $arrays[] = $row;
            }
        }

        return $arrays;
    }
}
