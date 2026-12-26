<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Copy;

use App\Service\Dossier\Copy\OrphanFiles;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The storage's sweep (step 15.2): only old files of a dossier that is not in the base go, and at the least doubt nothing does. */
final class OrphanFilesTest extends KernelTestCase
{
    private const string NOW = '2026-12-26 04:47';

    private string $directory;
    private Connection $connection;
    private TestHandler $log;

    /** The highest number of the base the test started from. */
    private int $last;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/peyra-orphans-'.bin2hex(random_bytes(6));
        $this->connection = self::getContainer()->get(Connection::class);
        $this->log = new TestHandler();
        $last = $this->connection->fetchOne('SELECT MAX(id) FROM dossier');
        self::assertIsNumeric($last);
        $this->last = (int) $last;
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));
        parent::tearDown();
    }

    public function testOnlyTheOldFilesOfADossierThatIsNotInTheBaseGo(): void
    {
        $this->dossier($this->last + 4);
        $this->dossier($this->last + 10);
        $this->witness();
        $orphan = [$this->file($this->last + 1, '-31 days'), $this->file($this->last + 1, '-200 days', 'einvoices')];
        $kept = [
            'recent' => $this->file($this->last + 2, '-29 days'),
            'old, beside a recent one' => $this->file($this->last + 3, '-200 days'),
            'recent, beside an old one' => $this->file($this->last + 3, '-1 hour'),
            'of a dossier in the base' => $this->file($this->last + 4, '-200 days'),
            'of a number not given yet' => $this->file($this->last + 11, '-200 days'),
            'an archive' => $this->write('archives/'.($this->last + 1).'/'.bin2hex(random_bytes(16)).'.zip', '-200 days'),
            'elsewhere' => $this->write('healthcheck/a.txt', '-200 days'),
        ];

        self::assertSame([$this->last + 1 => 2], $this->swept(dryRun: true));
        self::assertFileExists($this->directory.'/'.$orphan[0]);

        self::assertSame([$this->last + 1 => 2], $this->swept());
        foreach ($orphan as $key) {
            self::assertFileDoesNotExist($this->directory.'/'.$key);
        }
        foreach ($kept as $why => $key) {
            self::assertFileExists($this->directory.'/'.$key, $why);
        }
        self::assertSame([], $this->swept());
    }

    /** Its files are old enough here, which no real transaction gives: the lock alone must hold them. */
    public function testADossierBeingMadeInAnOpenTransactionKeepsItsFiles(): void
    {
        $params = $this->connection->getParams();
        unset($params['wrapperClass']);
        $other = DriverManager::getConnection($params);
        $other->beginTransaction();
        try {
            $this->dossier($this->last + 5, $other);
            $this->dossier($this->last + 10);
            $this->witness();
            $made = $this->file($this->last + 5, '-200 days');

            self::assertSame([], $this->swept());
            self::assertFileExists($this->directory.'/'.$made);
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertSame([$this->last + 5 => 1], $this->swept(), 'Given up, its files are nobody’s.');
    }

    public function testABaseThatIsNotThisStoragesDeletesNothing(): void
    {
        $this->dossier($this->last + 10);
        $file = $this->file($this->last + 1, '-200 days');

        self::assertSame([], $this->swept());
        self::assertFileExists($this->directory.'/'.$file);
        self::assertTrue($this->log->hasErrorRecords());
    }

    public function testARunDeletesSoManyFilesAndTheNextTakesUpTheRest(): void
    {
        $this->dossier($this->last + 10);
        $this->witness();
        for ($i = 0; $i < OrphanFiles::FILES + 3; ++$i) {
            $this->file($this->last + 1, '-40 days');
        }
        $this->file($this->last + 2, '-40 days');

        self::assertSame([$this->last + 1 => OrphanFiles::FILES], $this->swept());
        self::assertSame([$this->last + 1 => 3, $this->last + 2 => 1], $this->swept());
    }

    /** @return array<int, int> files by dossier's number */
    private function swept(bool $dryRun = false): array
    {
        $files = new DossierFiles(new Filesystem(new LocalFilesystemAdapter($this->directory)));

        return array_map(static fn (array $one): int => $one['files'], new OrphanFiles($files, $this->connection, new Logger('test', [$this->log]))->sweep(new \DateTimeImmutable(self::NOW), $dryRun));
    }

    /** A file the base names, there. */
    private function witness(): void
    {
        $key = $this->connection->fetchOne('SELECT file_key FROM document ORDER BY id DESC LIMIT 1');
        self::assertIsString($key);
        $this->write($key, '-200 days');
    }

    private function file(int $dossier, string $age, string $category = 'pieces'): string
    {
        return $this->write('dossiers/'.$dossier.'/'.$category.'/'.bin2hex(random_bytes(16)).'.pdf', $age);
    }

    private function write(string $key, string $age): string
    {
        $path = $this->directory.'/'.$key;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), recursive: true);
        }
        file_put_contents($path, 'x');
        touch($path, new \DateTimeImmutable(self::NOW)->modify($age)->getTimestamp());

        return $key;
    }

    /** A dossier of that number, the first template's row again. */
    private function dossier(int $id, ?Connection $in = null): void
    {
        $in ??= $this->connection;
        $row = $in->fetchAssociative('SELECT * FROM dossier ORDER BY id LIMIT 1');
        self::assertIsArray($row);
        $in->insert('dossier', ['id' => $id, 'delivered_as' => null] + $row);
    }
}
