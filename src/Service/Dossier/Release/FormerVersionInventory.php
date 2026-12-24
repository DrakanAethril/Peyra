<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Repository\Dossier\DossierRepository;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * What goes with a former version, line by line in French: the list the deletion prints before it writes anything, and
 * its `--dry-run` alone. Every row is named; the files are counted.
 */
final readonly class FormerVersionInventory
{
    public function __construct(
        private DossierRepository $dossiers,
        private DeliveredTemplates $templates,
        private DossierFiles $files,
        private Connection $connection,
    ) {
    }

    /** @return list<string> */
    public function lines(FormerVersion $version): array
    {
        $lines = [];
        foreach ($version->templates as $id) {
            $template = $this->dossiers->find($id) ?? throw new \LogicException('Just read.');
            $touched = $this->templates->isTouched($template) ? ', modifié depuis son installation' : '';
            $lines[] = \sprintf('Modèle commun n° %d « %s »%s%s', $id, $template->getLibraryTitle(), $touched, $this->beside($template));
        }
        foreach ($version->duplicates as $id) {
            $template = $this->dossiers->find($id) ?? throw new \LogicException('Just read.');
            $lines[] = \sprintf('Modèle n° %d « %s », copié de l’ancienne version%s%s', $id, $template->getLibraryTitle(), self::owner($template), $this->beside($template));
        }
        foreach ($this->rows('SELECT d.id, d.title, c.name AS class, u.display_name AS author, s.title AS exam,
                (SELECT COUNT(*) FROM exam_candidate x WHERE x.session_id = s.id AND x.started_at IS NOT NULL) AS started
            FROM distribution d JOIN school_class c ON c.id = d.school_class_id LEFT JOIN user_account u ON u.id = d.author_id LEFT JOIN exam_session s ON s.distribution_id = d.id
            WHERE d.id IN (?) ORDER BY d.id', $version->distributions) as $row) {
            $lines[] = \sprintf('Distribution n° %s « %s », classe %s, par %s%s', $row['id'], $row['title'], $row['class'], '' === $row['author'] ? 'un compte supprimé' : $row['author'],
                '' === $row['exam'] ? '' : \sprintf(', épreuve « %s » (%s)', $row['exam'], '0' === $row['started'] ? 'pas commencée' : 'commencée'));
        }
        foreach ([...$version->handedOut, ...$version->others] as $id) {
            $dossier = $this->dossiers->find($id) ?? throw new \LogicException('Just read.');
            $lines[] = \sprintf('%s n° %d%s%s', $dossier->getKind()->label(), $id, self::owner($dossier), $this->beside($dossier));
        }
        foreach ($this->rows('SELECT m.id, m.title, m.author_id, u.display_name AS author, k.dossier_id AS played FROM mission m LEFT JOIN user_account u ON u.id = m.author_id LEFT JOIN mission_answer_key k ON k.mission_id = m.id WHERE m.id IN (?) ORDER BY m.id', $version->missions) as $row) {
            $lines[] = \sprintf('Mission n° %s « %s », %s%s', $row['id'], $row['title'], '' === $row['author'] ? 'commune' : 'de '.$row['author'], '' === $row['played'] ? '' : ', avec le dossier de son corrigé n° '.$row['played']);
        }
        $all = $this->everyDossier($version);
        $lines[] = \sprintf('Fichiers du stockage : %d, les archives à emporter en plus, dans %d dossiers (points de restauration, corrigés et dépôts Sage compris)', array_sum(array_map(fn (int $id): int => \count($this->files->keys($id)), $all)), \count($all));

        return $lines;
    }

    /** @return list<int> every dossier that goes, those a restore point, an answer key or a deposit holds included */
    private function everyDossier(FormerVersion $version): array
    {
        $all = [...$version->templates, ...$version->duplicates, ...$version->handedOut, ...$version->others];
        $all = [...$all, ...$this->ids('SELECT dossier_id FROM mission_answer_key WHERE dossier_id IS NOT NULL AND mission_id IN (?)', $version->missions)];
        $all = [...$all, ...$this->ids('SELECT deposit_dossier_id FROM sage_deposit WHERE deposit_dossier_id IS NOT NULL AND copy_id IN (?)', $all)];

        return array_values(array_unique([...$all, ...$this->ids('SELECT snapshot_id FROM restore_point WHERE dossier_id IN (?)', $all)]));
    }

    /** What hangs from the dossier: « , 2 points de restauration, 1 archive à emporter ». */
    private function beside(Dossier $dossier): string
    {
        $said = '';
        foreach ([
            'SELECT id FROM restore_point WHERE dossier_id IN (?)' => ['point de restauration', 'points de restauration'],
            'SELECT id FROM dossier_take_away WHERE dossier_id IN (?)' => ['archive à emporter', 'archives à emporter'],
            'SELECT id FROM sage_deposit WHERE copy_id IN (?)' => ['dépôt Sage', 'dépôts Sage'],
        ] as $sql => [$one, $several]) {
            $count = \count($this->ids($sql, [(int) $dossier->getId()]));
            $said .= 0 === $count ? '' : \sprintf(', %d %s', $count, $count > 1 ? $several : $one);
        }

        return $said;
    }

    private static function owner(Dossier $dossier): string
    {
        return null === $dossier->getOwner() ? '' : ', de '.$dossier->getOwner()->getDisplayName();
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function ids(string $sql, array $ids): array
    {
        return [] === $ids ? [] : array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn($sql, [$ids], [ArrayParameterType::INTEGER]));
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array<string, string>>
     */
    private function rows(string $sql, array $ids): array
    {
        return [] === $ids ? [] : array_map(
            static fn (array $row): array => array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', $row),
            $this->connection->fetchAllAssociative($sql, [$ids], [ArrayParameterType::INTEGER]),
        );
    }
}
