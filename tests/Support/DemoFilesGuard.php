<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The file storage of the test process kept as the test database is: the files of its own rows put
 * back after each test, the files of rolled-back rows removed - as DAMA does for the rows.
 *
 * The test database is prepared with the demonstration installed (tests/README.md), its pièces in
 * the process's file storage (`var/test-storage<token>`). DAMA rolls each test's rows back, never
 * its files: a test that deletes some (a return to a restore point, a dossier deleted) would leave
 * the demonstration's rows naming files that are gone, and every dossier a test makes (a copy, a
 * Sage deposit: a copy of a copy) leaves its files under the id of a dossier that was rolled back.
 *
 * Those leftovers once piled up run after run (`bin/phpunit` on `var/test-storage`, ParaTest run
 * twice on the same copies) until the storage passed the size this guard keeps in memory, and the
 * guard then guarded nothing: the next test that deleted the demonstration (LibraryScreensTest,
 * DemoInstallCommandTest) deleted its files for good, and every copy of it failed afterwards
 * (steps 8.4 to 8.10, fixed at 8.11). So, when the process starts, the folders `dossiers/<id>` of
 * dossiers its database does not hold are removed (ids are never given twice: such a folder belongs
 * to rows that were rolled back), the files left (a few megabytes: the demonstration's) are read
 * once, and after each test every dossier folder is put back as it was: a missing file written
 * again, an added file removed, a folder of a dossier the test made removed.
 */
final class DemoFilesGuard implements Extension
{
    /** Above this, the files are not kept (a storage that is not the demonstration's): nothing is guarded. */
    private const int MAX_BYTES = 64 * 1024 * 1024;

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $token = getenv('TEST_TOKEN');
        $token = \is_string($token) ? $token : '';
        $root = \dirname(__DIR__, 2).'/var/test-storage'.$token;
        $dossiers = self::dossierIds($token);
        if (null !== $dossiers) {
            foreach (self::folderIds($root) as $id) {
                if (!isset($dossiers[$id])) {
                    self::remove($root.'/dossiers/'.$id);
                }
            }
        }
        $files = self::read($root);
        if (null === $files) {
            return;
        }

        $facade->registerSubscriber(new class($root, $files) implements FinishedSubscriber {
            /** @var array<int, true> the dossier folders present when the process started */
            private readonly array $folders;

            /** @param array<string, string> $files */
            public function __construct(private readonly string $root, private readonly array $files)
            {
                $folders = [];
                foreach (array_keys($files) as $path) {
                    if (1 === preg_match('#^dossiers/(\d+)/#', $path, $match)) {
                        $folders[(int) $match[1]] = true;
                    }
                }
                $this->folders = $folders;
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
                foreach (DemoFilesGuard::folderIds($this->root) as $id) {
                    $folder = $this->root.'/dossiers/'.$id;
                    if (!isset($this->folders[$id])) {
                        DemoFilesGuard::remove($folder);
                        continue;
                    }
                    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
                    foreach ($iterator as $file) {
                        if ($file instanceof \SplFileInfo && $file->isFile() && !isset($this->files[substr($file->getPathname(), \strlen($this->root) + 1)])) {
                            @unlink($file->getPathname());
                        }
                    }
                }
            }
        });
    }

    /** @return list<int> the ids of the folders under `dossiers/` */
    public static function folderIds(string $root): array
    {
        $ids = [];
        foreach (glob($root.'/dossiers/*', \GLOB_ONLYDIR) ?: [] as $folder) {
            $name = basename($folder);
            if (1 === preg_match('/^\d+$/', $name)) {
                $ids[] = (int) $name;
            }
        }

        return $ids;
    }

    public static function remove(string $folder): void
    {
        if (!is_dir($folder)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($folder);
    }

    /**
     * The ids of the dossiers the process's test database holds (config/packages/doctrine.yaml:
     * `<database>_test<token>`), or null when it cannot be asked - then no folder is removed.
     *
     * @return array<int, true>|null
     */
    private static function dossierIds(string $token): ?array
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        if (!\is_string($url) || '' === $url) {
            return null;
        }
        try {
            $parameters = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
            $parameters['dbname'] = ($parameters['dbname'] ?? '').'_test'.$token;
            $connection = DriverManager::getConnection($parameters);
            try {
                $ids = [];
                foreach ($connection->fetchFirstColumn('SELECT id FROM dossier') as $id) {
                    if (is_numeric($id)) {
                        $ids[(int) $id] = true;
                    }
                }

                return $ids;
            } finally {
                $connection->close();
            }
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, string>|null the files under the storage, by path relative to it; null when too many to keep */
    private static function read(string $root): ?array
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
                return null;
            }
            $files[substr($file->getPathname(), \strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
        }

        return $files;
    }
}
