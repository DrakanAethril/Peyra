<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The files of the test database's own rows put back after each test, as DAMA puts back the rows.
 *
 * The test database is prepared with the demonstration installed (tests/README.md), its pièces in
 * the process's file storage (`var/test-storage<token>`). DAMA rolls each test's rows back, never
 * its files: a test that deletes some (a return to a restore point, a dossier deleted) would leave
 * the demonstration's rows naming files that are gone, and a test that adds a pièce to the
 * demonstration would leave a file no row names - which the next copy of that dossier would carry.
 * So the files present when the process starts (a few megabytes: the demonstration's) are read once,
 * and after each test every dossier folder they live in is put back as it was: a missing file
 * written again, an added one removed. Files under other dossiers stay, as before: they sit under
 * the id of a dossier that was rolled back, and ids are never given twice.
 */
final class DemoFilesGuard implements Extension
{
    /** Above this, the files are not kept (a storage that is not the demonstration's): nothing is guarded. */
    private const int MAX_BYTES = 64 * 1024 * 1024;

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $token = getenv('TEST_TOKEN');
        $root = \dirname(__DIR__, 2).'/var/test-storage'.(\is_string($token) ? $token : '');
        $files = self::read($root);
        if ([] === $files) {
            return;
        }

        $facade->registerSubscriber(new class($root, $files) implements FinishedSubscriber {
            /** @param array<string, string> $files */
            public function __construct(private readonly string $root, private readonly array $files)
            {
            }

            public function notify(Finished $event): void
            {
                foreach ($this->files as $path => $bytes) {
                    $file = $this->root.'/'.$path;
                    if (!is_file($file)) {
                        @mkdir(\dirname($file), 0777, true);
                        file_put_contents($file, $bytes);
                    }
                }
                foreach ($this->folders() as $folder) {
                    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root.'/'.$folder, \FilesystemIterator::SKIP_DOTS));
                    foreach ($iterator as $file) {
                        if ($file instanceof \SplFileInfo && $file->isFile() && !isset($this->files[substr($file->getPathname(), \strlen($this->root) + 1)])) {
                            @unlink($file->getPathname());
                        }
                    }
                }
            }

            /** @return list<string> the dossier folders the guarded files live in (`dossiers/12`) */
            private function folders(): array
            {
                $folders = [];
                foreach (array_keys($this->files) as $path) {
                    $parts = explode('/', $path);
                    if (\count($parts) > 2 && is_dir($this->root.'/'.$parts[0].'/'.$parts[1])) {
                        $folders[$parts[0].'/'.$parts[1]] = true;
                    }
                }

                return array_keys($folders);
            }
        });
    }

    /** @return array<string, string> the files under the storage, by path relative to it; none when too many to keep */
    private static function read(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        $total = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $total += $file->getSize();
            if ($total > self::MAX_BYTES) {
                return [];
            }
            $files[substr($file->getPathname(), \strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
        }

        return $files;
    }
}
