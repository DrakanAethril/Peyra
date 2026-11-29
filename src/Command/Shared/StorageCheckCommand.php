<?php

declare(strict_types=1);

namespace App\Command\Shared;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Diagnostic, never scheduled (docs/production.md): can Peyra write, read, list and delete in the
 * storage of the dossiers' files - the very operations the bucket's IAM policy grants. It works on
 * one file of its own under `healthcheck/`, which it deletes, and touches nothing of a dossier.
 * Prints the kind of storage and the bucket's name, never a key.
 */
#[AsCommand(name: 'app:storage:check', description: 'Dit si le stockage des fichiers répond : écrire, lire, lister, supprimer')]
final class StorageCheckCommand extends Command
{
    public function __construct(
        #[Target('documents.storage')]
        private readonly FilesystemOperator $storage,
        #[Autowire(env: 'PEYRA_STORAGE')]
        private readonly string $kind,
        #[Autowire(env: 'S3_BUCKET')]
        private readonly string $bucket,
        #[Autowire(env: 'S3_PREFIX')]
        private readonly string $prefix,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Stockage des fichiers');
        $io->definitionList(
            ['Stockage' => 's3' === $this->kind ? 'S3 (PEYRA_STORAGE=s3)' : 'dossier local (PEYRA_STORAGE='.$this->kind.')'],
            ...('s3' === $this->kind ? [['Compartiment' => $this->bucket], ['Préfixe' => '' === $this->prefix ? 'aucun' : $this->prefix]] : []),
        );

        $directory = 'healthcheck';
        $path = $directory.'/'.bin2hex(random_bytes(8)).'.txt';
        $contents = 'Contrôle de Peyra '.bin2hex(random_bytes(8));
        $step = 'écrire';
        try {
            $this->storage->write($path, $contents);
            $step = 'lire';
            if ($this->storage->read($path) !== $contents) {
                throw new \RuntimeException('Le fichier relu n’est pas celui qui a été écrit.');
            }
            // As a pièce is served (DocumentController::download()): read as a stream, which the
            // S3 client opens through PHP's own TLS rather than curl's.
            $step = 'lire en flux';
            $stream = $this->storage->readStream($path);
            $streamed = stream_get_contents($stream);
            fclose($stream);
            if ($streamed !== $contents) {
                throw new \RuntimeException('Le fichier relu en flux n’est pas celui qui a été écrit.');
            }
            $step = 'taille';
            if ($this->storage->fileSize($path) !== \strlen($contents)) {
                throw new \RuntimeException('La taille lue n’est pas celle du fichier écrit.');
            }
            $step = 'lister';
            $found = false;
            foreach ($this->storage->listContents($directory, true) as $item) {
                $found = $found || $item->path() === $path;
            }
            if (!$found) {
                throw new \RuntimeException('Le fichier écrit n’apparaît pas dans la liste du dossier.');
            }
            $step = 'supprimer';
            $this->storage->delete($path);
            if ($this->storage->fileExists($path)) {
                throw new \RuntimeException('Le fichier supprimé existe encore.');
            }
        } catch (FilesystemException|\RuntimeException $failure) {
            $io->error([\sprintf('Échec à l’étape « %s » : %s', $step, $failure->getMessage()), 'AccessDenied : la clé ou la politique ; NoSuchBucket : le nom ou la région (docs/production.md).']);

            return Command::FAILURE;
        }
        $io->success('Le stockage écrit, lit, liste et supprime.');

        return Command::SUCCESS;
    }
}
