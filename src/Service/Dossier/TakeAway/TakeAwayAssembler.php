<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Service\Shared\FrenchFormat;

/**
 * Writes the archive (step 6.4a): LISEZ-MOI.txt, the files of the plan, then manifeste.json - every file with its
 * size and SHA-256, and what the archive's own page (TakeAwayPage: `index.html` and `peyra/`, at its root) reads
 * beside the base. ZipArchive takes each file from the disk when it closes, so no file is held in memory; what is
 * already compressed is stored as it is (not the PDFs: Chromium's lose a third). Nothing here says that something was left out on purpose.
 */
final readonly class TakeAwayAssembler
{
    public const string FORMAT = 'peyra-archive/1';

    private const array FOLDERS = [
        'base' => ['base/dossier.sqlite', 'la base de données du dossier, à ouvrir avec DB Browser for SQLite ou tout outil qui lit SQLite ; chaque table et chaque colonne y est commentée'],
        'fec' => ['fec/', 'le fichier des écritures comptables (FEC) de chaque exercice, sous son nom légal'],
        'etat' => ['etats/', 'les états du dossier, en PDF et en tableur quand les deux existent'],
        'bulletin' => ['paie/', 'les bulletins de paie validés'],
        'dsn' => ['paie/DSN/', 'les dépôts acceptés du portail social simulé : accusé, fichier technique de simulation, attestation France Travail d’une fin de contrat'],
        'facture' => ['ventes/', 'les factures émises'],
        'piece' => ['pieces/', 'les pièces reçues'],
        'requete' => ['requetes/', 'les requêtes SQL enregistrées dans le dossier'],
        'piste' => ['piste-audit.xlsx', 'la piste d’audit, qui a fait quoi et quand'],
    ];

    public function __construct(
        private TakeAwayPage $page,
    ) {
    }

    /** @param list<string> $unprinted labels of the PDFs that could not be made */
    public function assemble(TakeAwayPlan $plan, array $unprinted): string
    {
        $path = $plan->directory.'/dossier.zip';
        @unlink($path);
        $files = array_values(array_filter($plan->files, static fn (array $file): bool => is_file($plan->onDisk($file['path']))));
        $missing = [...$plan->missing, ...$unprinted];
        $manifest = [
            'format' => self::FORMAT,
            'societe' => $plan->company,
            'prepare_pour' => $plan->person,
            'lu_le' => $plan->readAt->format(\DATE_ATOM),
            'date_du_dossier' => $plan->dossierDate->format('Y-m-d'),
            ...$plan->contents,
            'absents' => $plan->absent,
            'manquants' => $missing,
        ];
        // The page lists the filings among the states: it knows no kind of its own for them.
        $shown = array_map(static fn (array $file): array => ['chemin' => $file['path'], 'type' => 'dsn' === $file['kind'] ? 'etat' : $file['kind'], 'libelle' => $file['label'], 'taille' => (int) filesize($plan->onDisk($file['path']))], $files);
        $files = [...$this->page->write($plan, [...$manifest, 'fichiers' => $shown]), ...$files];
        $readMe = self::readMe($plan, $files, $missing);

        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL)) {
            throw new \RuntimeException('The archive cannot be written.');
        }
        $listed = [['chemin' => 'LISEZ-MOI.txt', 'type' => 'notice', 'libelle' => 'À lire d’abord', 'taille' => \strlen($readMe), 'sha256' => hash('sha256', $readMe)]];
        $zip->addFromString('LISEZ-MOI.txt', $readMe);
        foreach ($files as $file) {
            $source = $plan->onDisk($file['path']);
            if (!$zip->addFile($source, $file['path'])) {
                throw new \RuntimeException('The archive cannot be written.');
            }
            if (1 === preg_match('/\.(xlsx|png|jpe?g|webp)$/', $file['path'])) {
                $zip->setCompressionName($file['path'], \ZipArchive::CM_STORE);
            }
            $listed[] = ['chemin' => $file['path'], 'type' => $file['kind'], 'libelle' => $file['label'], 'taille' => (int) filesize($source), 'sha256' => (string) hash_file('sha256', $source)];
        }
        $zip->addFromString('manifeste.json', json_encode([...$manifest, 'fichiers' => $listed], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)."\n");
        if (!$zip->close()) {
            throw new \RuntimeException('The archive cannot be written.');
        }

        return $path;
    }

    /**
     * @param list<array{path: string, label: string, kind: string, page: string|null}> $files
     * @param list<string>                                                              $missing
     */
    private static function readMe(TakeAwayPlan $plan, array $files, array $missing): string
    {
        $kinds = array_count_values(array_column($files, 'kind'));
        $lines = [
            mb_strtoupper($plan->company),
            \sprintf('Dossier au %s, préparé pour %s.', FrenchFormat::date($plan->dossierDate), $plan->person),
            \sprintf('Données lues le %s à %s : tous les fichiers disent l’état du dossier à cet instant.', FrenchFormat::date($plan->readAt), $plan->readAt->format('H:i')),
            '',
            'POUR LE CONSULTER',
            '',
            'Décompressez toute l’archive (sous Windows : clic droit sur le fichier, « Extraire tout »), puis ouvrez index.html par un double clic.',
            'La page s’ouvre dans Chrome, Edge ou Firefox, sans connexion ; rien de ce que vous y faites ne quitte l’ordinateur.',
            '',
            'CE QUE CONTIENT L’ARCHIVE',
            '',
        ];
        $lines[] = '- index.html : la page de consultation du dossier ; peyra/ contient ses fichiers.';
        foreach (self::FOLDERS as $kind => [$place, $what]) {
            $count = $kinds[$kind] ?? 0;
            if ($count > 0) {
                $lines[] = '- '.$place.(str_ends_with($place, '/') ? \sprintf(' (%d fichier%s)', $count, $count > 1 ? 's' : '') : '').' : '.$what.'.';
            }
        }
        $lines[] = '- manifeste.json : la liste de tous les fichiers, avec leur taille et leur empreinte SHA-256.';
        if ([] !== $plan->absent) {
            $lines = [...$lines, '', 'ÉTATS ABSENTS', '', ...array_map(static fn (string $line): string => '- '.$line, $plan->absent)];
        }
        if ([] !== $missing) {
            $lines = [...$lines, '', 'FICHIERS QUI N’ONT PAS PU ÊTRE PRODUITS', '', 'Préparez une nouvelle archive pour les obtenir, ou éditez-les depuis le dossier.', '', ...array_map(static fn (string $line): string => '- '.$line, $missing)];
        }

        // Read by the Notepad of any Windows: a BOM, CRLF.
        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }
}
