<?php

declare(strict_types=1);

namespace App\Tests\Service\SqlLab;

use App\Service\SqlLab\HiddenTables;
use App\Service\SqlLab\SchemaDiagram;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueryFailed;
use App\Service\SqlLab\TeachingSchema;
use PHPUnit\Framework\TestCase;

/**
 * The teaching schema (step 5.6, conception § 7): a dozen tables named in French without accents,
 * every key pointing at a column that exists, the DDL keeping its comments in the SQLite file, and
 * the base written and read back exactly - amounts in euros as written, a reference query run
 * read-only.
 */
final class TeachingSchemaTest extends TestCase
{
    private ?string $path = null;

    protected function tearDown(): void
    {
        if (null !== $this->path) {
            @unlink($this->path);
        }
    }

    public function testTheTablesAreReadableAndTheirKeysExist(): void
    {
        $tables = TeachingSchema::tables();
        self::assertSame(['compte', 'journal', 'tiers', 'ecriture', 'ligne_ecriture', 'article', 'facture', 'ligne_facture', 'reglement', 'mouvement_stock', 'salarie', 'bulletin', 'immobilisation'], TeachingSchema::tableNames());
        $columns = [];
        foreach ($tables as $table) {
            self::assertNotSame('', $table->comment);
            self::assertCount(1, array_filter($table->columns, static fn ($column): bool => $column->primary), $table->name.' has one key');
            foreach ($table->columns as $column) {
                self::assertMatchesRegularExpression('/^[a-z][a-z_]*$/', $column->name, 'French names without accents');
                self::assertNotSame('', $column->comment, $table->name.'.'.$column->name);
                $columns[$table->name.'.'.$column->name] = true;
            }
            self::assertMatchesRegularExpression('/^[a-z][a-z_]*$/', $table->name);
        }
        foreach ($tables as $table) {
            foreach ($table->columns as $column) {
                if (null !== $column->references) {
                    self::assertArrayHasKey($column->references, $columns, $table->name.'.'.$column->name.' refers to a column that exists');
                }
            }
        }
        $diagram = SchemaDiagram::layout($tables);
        self::assertCount(\count($tables), $diagram['boxes']);
        self::assertCount(\count(array_filter(array_keys($columns), static fn (string $name): bool => null !== TeachingSchema::table(explode('.', $name)[0])->columns[array_search(explode('.', $name)[1], TeachingSchema::table(explode('.', $name)[0])->columnNames(), true)]->references)), $diagram['links']);
    }

    /** The Requêteur's « Tables affichées »: the diagram of the tables left closes its gaps. */
    public function testTheDiagramOfSomeTablesClosesItsGaps(): void
    {
        $places = static function (array $diagram): array {
            $at = [];
            foreach ($diagram['boxes'] as $box) {
                $at[$box['table']->name] = [$box['x'], $box['y']];
            }

            return $at;
        };
        $full = SchemaDiagram::layout(TeachingSchema::tables());
        // Unknown names and empty pieces are ignored; the order is the schema's.
        $hidden = HiddenTables::fromCookie('bulletin.inconnue..salarie.ligne_ecriture');
        self::assertSame(['ligne_ecriture', 'salarie', 'bulletin'], $hidden);
        $some = SchemaDiagram::layout(HiddenTables::shown($hidden));

        self::assertCount(10, $some['boxes']);
        // salarie and bulletin held the last column alone: it is dropped.
        self::assertSame($full['width'] - SchemaDiagram::WIDTH - SchemaDiagram::GAP_X, $some['width']);
        // In the first column, immobilisation moves up to where ligne_ecriture stood; compte stays.
        self::assertSame($places($full)['ligne_ecriture'], $places($some)['immobilisation']);
        self::assertSame($places($full)['compte'], $places($some)['compte']);
        foreach ($some['links'] as $link) {
            self::assertNotContains($link['to'], $hidden);
            self::assertNotContains(explode('.', $link['from'])[0], $hidden);
        }

        self::assertSame(['width' => 0, 'height' => 0, 'boxes' => [], 'links' => []], SchemaDiagram::layout([]));
        self::assertSame([], HiddenTables::fromCookie(null));
    }

    public function testTheBaseKeepsItsCommentsAndItsAmountsAsWritten(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-sql-');
        SqlDatabaseFile::fill($this->path, [
            'compte' => [
                ['numero' => '411000', 'intitule' => 'Clients', 'classe' => 4, 'lettrable' => 1, 'collectif' => 1],
                ['numero' => '706000', 'intitule' => 'Prestations de services', 'classe' => 7, 'lettrable' => 0, 'collectif' => 0],
            ],
            'journal' => [['code' => 'VTE', 'intitule' => 'Ventes', 'type' => 'ventes', 'compte_contrepartie' => null]],
            'tiers' => [['id' => 7, 'code' => 'C0007', 'nom' => 'Atelier Dumas EURL', 'type' => 'client', 'compte' => '411000', 'code_auxiliaire' => '411DUMAS', 'siren' => null, 'ville' => 'Montbrison', 'mode_reglement' => 'virement']],
            'ecriture' => [['id' => 1, 'journal' => 'VTE', 'numero' => 'VTE-2026-00001', 'date' => '2026-03-31', 'piece' => 'FV-1', 'libelle' => 'Facture Dumas', 'etat' => 'validee', 'contrepassation_de' => null]],
            'ligne_ecriture' => [
                ['id' => 1, 'ecriture_id' => 1, 'compte' => '411000', 'tiers_id' => 7, 'libelle' => 'Dumas', 'debit' => '1234.50', 'credit' => '0.00', 'echeance' => '2026-04-30', 'lettrage' => null],
                ['id' => 2, 'ecriture_id' => 1, 'compte' => '706000', 'tiers_id' => null, 'libelle' => 'Dumas', 'debit' => '0.00', 'credit' => '1234.50', 'echeance' => null, 'lettrage' => null],
            ],
        ]);

        $master = SqlDatabaseFile::run($this->path, "SELECT sql FROM sqlite_master WHERE name = 'ligne_ecriture'");
        self::assertStringContainsString('-- Montant au débit en euros', (string) $master->rows[0][0]);
        self::assertStringContainsString('ecriture_id INTEGER REFERENCES ecriture(id)', (string) $master->rows[0][0]);

        $result = SqlDatabaseFile::run($this->path, "SELECT t.code, SUM(l.debit - l.credit) AS solde, MIN(l.echeance) FROM ligne_ecriture l JOIN tiers t ON t.id = l.tiers_id WHERE l.compte LIKE '411%' GROUP BY t.code");
        self::assertSame(['code', 'solde', 'MIN(l.echeance)'], $result->columns);
        self::assertSame([['C0007', '1234.5', '2026-04-30']], $result->rows);
        self::assertSame([['0']], SqlDatabaseFile::run($this->path, 'SELECT COUNT(*) FROM facture')->rows);
    }

    public function testAReferenceQueryCannotWrite(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-sql-');
        SqlDatabaseFile::fill($this->path, []);

        $this->expectException(SqlQueryFailed::class);
        SqlDatabaseFile::run($this->path, "INSERT INTO journal (code, intitule, type) VALUES ('X', 'X', 'ventes')");
    }
}
