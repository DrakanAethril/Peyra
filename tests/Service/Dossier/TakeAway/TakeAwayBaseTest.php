<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\TakeAway;

use App\Enum\Mission\MissionModule;
use App\Service\Dossier\TakeAway\TakeAwayBase;
use App\Service\Dossier\TakeAway\TakeAwayScope;
use App\Service\SqlLab\SqlDatabaseFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The tables an archive's base lacks when a module is closed: none of them, and no key naming one (step 6.4, rule 2). */
final class TakeAwayBaseTest extends TestCase
{
    /** @return iterable<string, array{list<MissionModule>, bool, list<string>}> */
    public static function scopes(): iterable
    {
        yield 'everything' => [MissionModule::cases(), true, []];
        yield 'the sales alone' => [[MissionModule::Sales], false, ['journal', 'ecriture', 'ligne_ecriture', 'mouvement_stock', 'salarie', 'bulletin', 'immobilisation']];
        yield 'the accounting alone' => [[MissionModule::Accounting], false, ['article', 'facture', 'ligne_facture', 'reglement', 'mouvement_stock', 'salarie', 'bulletin', 'immobilisation']];
        yield 'the closing, without the assets' => [[MissionModule::Closing], false, ['journal', 'ecriture', 'ligne_ecriture', 'article', 'facture', 'ligne_facture', 'reglement', 'mouvement_stock', 'salarie', 'bulletin', 'immobilisation']];
    }

    /**
     * @param list<MissionModule> $modules
     * @param list<string>        $absent
     */
    #[DataProvider('scopes')]
    public function testNoTraceOfAnAbsentTable(array $modules, bool $assets, array $absent): void
    {
        self::assertSame($absent, TakeAwayBase::absent(new TakeAwayScope($modules, $assets)));

        $path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-');
        SqlDatabaseFile::fill($path, [], $absent);
        $pdo = new \PDO('sqlite:'.$path);
        $names = $pdo->query('SELECT name FROM sqlite_master WHERE type = \'table\'')->fetchAll(\PDO::FETCH_COLUMN);
        $schema = implode("\n", $pdo->query('SELECT sql FROM sqlite_master')->fetchAll(\PDO::FETCH_COLUMN));
        unlink($path);
        self::assertCount(13 - \count($absent), $names);
        self::assertSame(1, substr_count($schema, 'CREATE TABLE compte '));
        foreach ($absent as $table) {
            self::assertNotContains($table, $names);
            self::assertStringNotContainsString('REFERENCES '.$table.'(', $schema);
        }
    }
}
