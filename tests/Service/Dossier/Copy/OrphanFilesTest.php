<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Copy;

use App\Service\Dossier\Copy\OrphanFiles;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The files left where no dossier is (step 15.2): listed, never deleted (review 15.R) - nothing tells a dossier lost by mistake from one that never was. */
final class OrphanFilesTest extends KernelTestCase
{
    private const string NOW = '2026-12-26 04:47';

    private string $directory;
    private Connection $connection;

    /** The highest number of the base the test started from. */
    private int $last;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/peyra-orphans-'.bin2hex(random_bytes(6));
        $this->connection = self::getContainer()->get(Connection::class);
        $last = $this->connection->fetchOne('SELECT MAX(id) FROM dossier');
        self::assertIsNumeric($last);
        $this->last = (int) $last;
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));
        parent::tearDown();
    }

    public function testTheOldFilesOfADossierThatIsNotInTheBaseAreListedAndStay(): void
    {
        self::assertSame([], $this->found(), 'An empty storage.');
        $this->dossier($this->last + 4);
        $orphans = [$this->file($this->last + 1, '-31 days'), $this->file($this->last + 1, '-200 days', 'einvoices'), $this->file($this->last + 11, '-200 days')];
        $this->file($this->last + 2, '-29 days');
        $this->file($this->last + 3, '-200 days');
        $this->file($this->last + 3, '-1 hour');
        $this->file($this->last + 4, '-200 days');
        $this->write('archives/'.($this->last + 1).'/'.bin2hex(random_bytes(16)).'.zip', '-200 days');

        self::assertSame([$this->last + 1 => 2, $this->last + 11 => 1], $this->found());
        foreach ($orphans as $key) {
            self::assertFileExists($this->directory.'/'.$key);
        }
    }

    /** A row lost by mistake, to be put back from a backup: the reason why nothing is deleted. */
    public function testTheOldFilesOfADossierLostTodayStay(): void
    {
        $this->dossier($this->last + 1);
        $file = $this->file($this->last + 1, '-200 days');
        self::assertSame([], $this->found());

        $this->connection->delete('dossier', ['id' => $this->last + 1]);
        self::assertSame([$this->last + 1 => 1], $this->found());
        self::assertFileExists($this->directory.'/'.$file);
    }

    /** Its files are old enough here, which no real transaction gives: the lock alone tells. */
    public function testADossierBeingMadeInAnOpenTransactionIsNotListed(): void
    {
        $params = $this->connection->getParams();
        unset($params['wrapperClass']);
        $other = DriverManager::getConnection($params);
        $other->beginTransaction();
        try {
            $this->dossier($this->last + 5, $other);
            $this->file($this->last + 5, '-200 days');

            self::assertSame([], $this->found());
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertSame([$this->last + 5 => 1], $this->found(), 'Given up, its files are nobody’s.');
    }

    /** @return array<int, int> files by dossier's number */
    private function found(): array
    {
        $files = new DossierFiles(new Filesystem(new LocalFilesystemAdapter($this->directory)));

        return array_map(static fn (array $one): int => $one['files'], new OrphanFiles($files, $this->connection)->find(new \DateTimeImmutable(self::NOW)));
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
