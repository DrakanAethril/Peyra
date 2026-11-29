<?php

declare(strict_types=1);

namespace App\Tests\Service\SqlLab;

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
