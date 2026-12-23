<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The disk an archive is made on, in the temporary directory of the container that prepares it: a directory per
 * asking (`jobs/<token>/`) - what was read, the pages to print, the plan written last, which says that the reading is
 * whole -, so that a work stopped in the middle goes on where it was; and `prints/`, the PDFs already printed, named
 * after their page: the invoices and payslips a class shares are printed once for everybody, and a state that did not
 * change is not printed again. The prints are capped, the oldest used go first; losing the whole directory costs time
 * only.
 */
final readonly class TakeAwayWorkshop
{
    /** What the prints may weigh: a dozen of whole companies. */
    public const int PRINTS_BYTES = 400 * 1024 * 1024;

    public function __construct(
        #[Autowire(param: 'peyra.take_away_dir')]
        private string $directory,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /** The asking's directory, created when it is not there. */
    public function open(string $token): string
    {
        $path = $this->directory.'/jobs/'.$token;
        $this->filesystem->mkdir([$path.'/files', $path.'/pages', $this->directory.'/prints'], 0o700);

        return $path;
    }

    public function close(string $token): void
    {
        $this->filesystem->remove($this->directory.'/jobs/'.$token);
    }

    /**
     * Removes the directories of the askings nobody waits for any more (a dossier deleted, a container stopped).
     *
     * @param list<string> $tokens those still to serve
     */
    public function sweep(array $tokens): void
    {
        foreach (glob($this->directory.'/jobs/*', \GLOB_ONLYDIR) ?: [] as $path) {
            if (!\in_array(basename($path), $tokens, true)) {
                $this->filesystem->remove($path);
            }
        }
    }

    public function print(string $page, string $dress): string
    {
        return $this->directory.'/prints/'.hash('sha256', $dress.$page).'.pdf';
    }

    /** Brings the prints back under their weight, the oldest used first. */
    public function trimPrints(int $limit = self::PRINTS_BYTES): void
    {
        $ages = [];
        $sizes = [];
        foreach (glob($this->directory.'/prints/*.pdf') ?: [] as $path) {
            $ages[$path] = (int) @filemtime($path);
            $sizes[$path] = (int) @filesize($path);
        }
        asort($ages);
        $weight = array_sum($sizes);
        foreach (array_keys($ages) as $path) {
            if ($weight <= $limit) {
                return;
            }
            $weight -= $sizes[$path];
            $this->filesystem->remove($path);
        }
    }
}
