<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Service\Accounting\Fec\FecFormat;
use App\Service\Mission\Sage\SageFecEntry;
use App\Service\Mission\Sage\SageFecFile;
use App\Service\Mission\Sage\SageFecReading;
use App\Service\Mission\Sage\SageFecRefusal;
use PHPUnit\Framework\TestCase;

/**
 * The reading of a Sage export on files written by hand - a purchase of 1 200,00 + 240,00 VAT
 * = 1 440,00 to the supplier, then its payment -, on each dialect, and on the exports imitated in
 * tests/Fixtures/Sage (see its LISEZ-MOI.md).
 */
final class SageFecReadingTest extends TestCase
{
    public function testAHandWrittenFileIsReadEntryByEntry(): void
    {
        $file = $this->file($this->text($this->rows()));

        self::assertCount(2, $file->entries);
        self::assertFalse($file->regrouped);
        self::assertSame('UTF-8', $file->encoding);
        self::assertSame('tabulation', $file->separatorLabel());
        self::assertSame([], $file->ignoredZones);
        self::assertSame(5, $file->lineCount());
        self::assertSame('2026-04-01', $file->firstDay->format('Y-m-d'));
        self::assertSame('2026-04-30', $file->lastDay->format('Y-m-d'));

        $purchase = $file->entries[0];
        self::assertSame(['AC', 'Achats', '1', '2026-04-01', 'F-001', 'Facture Faure', 2], [$purchase->journal, $purchase->journalLabel, $purchase->number, $purchase->date->format('Y-m-d'), $purchase->piece, $purchase->label, $purchase->line]);
        self::assertTrue($purchase->isBalanced());
        self::assertSame(144_000, $purchase->debit()->cents);
        $supplier = $purchase->lines[2];
        self::assertSame([4, '40100000', 'Fournisseurs', '401FAUR', 'Faure SA', 0, 144_000], [$supplier->line, $supplier->account, $supplier->accountLabel, $supplier->auxiliary, $supplier->auxiliaryLabel, $supplier->debit->cents, $supplier->credit->cents]);
        self::assertSame('Règlement Faure', $file->entries[1]->label);
    }

    public function testAnEmptyFileOrAFileWithoutEntriesIsRefused(): void
    {
        self::assertSame('Le fichier « sage.txt » est vide.', $this->refusal('')->message);
        self::assertSame('Le fichier « sage.txt » est vide.', $this->refusal("\r\n  \r\n")->message);
        self::assertSame('Le fichier « sage.txt » ne contient aucune écriture.', $this->refusal($this->text([]))->message);
        // Lines at zero are dropped, and with them the only entry.
        self::assertSame('Le fichier « sage.txt » ne contient aucune écriture.', $this->refusal($this->text([$this->row(['CompteNum' => '60100000', 'Debit' => '0,00', 'Credit' => '0,00'])]))->message);
    }

    public function testAFirstLineThatDoesNotNameTheEighteenZonesIsNotAFec(): void
    {
        $refusal = $this->refusal(implode(',', FecFormat::COLUMNS)."\r\nAC,Achats\r\n");
        self::assertSame(1, $refusal->line);
        self::assertStringStartsWith('La première ligne de « sage.txt » doit nommer les dix-huit zones du FEC (JournalCode, JournalLib,', $refusal->message);
        self::assertStringContainsString('elle n’en nomme aucune. Ce fichier n’est pas un FEC : dans Sage 100, exportez-le par Fichier › Exporter › Format Trésorerie Sage, Ciel et FEC, puis « Fichier des écritures comptables » ; dans Sage 50, exportez le fichier des écritures comptables (FEC).', $refusal->message);

        $header = array_values(array_diff(FecFormat::COLUMNS, ['PieceRef', 'ValidDate']));
        self::assertStringContainsString('il y manque : PieceRef, ValidDate.', $this->refusal(implode("\t", $header)."\r\n")->message);
    }

    public function testABalanceOrAGeneralLedgerIsRecognisedByItsFirstLine(): void
    {
        $expected = 'Ce fichier ressemble à une balance ou à un grand livre : ses comptes y sont totalisés et ses écritures perdues. Déposez le fichier des écritures comptables (FEC) : dans Sage 100';
        self::assertStringStartsWith($expected, $this->refusal("Compte;Intitulé;Débit;Crédit;Solde\r\n60100000;Achats;10,00;0,00;10,00\r\n")->message);
        self::assertStringStartsWith($expected, $this->refusal("Compte\tDate\tLibellé\tDébit\tCrédit\tCUMUL\r\n")->message);
        self::assertStringStartsWith($expected, $this->refusal("N° compte|Report|Débit|Crédit\r\n")->message);
        // In Windows-1252, as a spreadsheet writes it.
        self::assertStringStartsWith($expected, $this->refusal(mb_convert_encoding("Compte;Intitulé;Débit\r\n", 'Windows-1252', 'UTF-8'))->message);
    }

    public function testALineThatCannotBeReadRefusesTheWholeFileAndNamesItsLineAndZone(): void
    {
        $rows = $this->rows();
        $rows[1][] = 'en trop';
        $refusal = $this->refusal($this->text($rows));
        self::assertSame(3, $refusal->line);
        self::assertStringStartsWith('Ligne 3 : 19 zones au lieu de 18, comme la première ligne.', $refusal->message);

        self::assertSame('Ligne 2, zone CompteNum : la zone est vide.', $this->refusalWith(0, ['CompteNum' => ''])->message);
        self::assertSame('Ligne 2, zone JournalCode : la zone est vide.', $this->refusalWith(0, ['JournalCode' => ''])->message);
        self::assertSame('Ligne 2, zone EcritureDate : date illisible « 20260431 » (attendue AAAAMMJJ, JJ/MM/AAAA ou AAAA-MM-JJ).', $this->refusalWith(0, ['EcritureDate' => '20260431'])->message);
        self::assertSame('Ligne 2, zone EcritureDate : date illisible « 1/4/2026 » (attendue AAAAMMJJ, JJ/MM/AAAA ou AAAA-MM-JJ).', $this->refusalWith(0, ['EcritureDate' => '1/4/2026'])->message);
        foreach (['1.200,00', '1 200,00', '1200,005', '12a', '-12-'] as $amount) {
            $refusal = $this->refusalWith(0, ['Debit' => $amount]);
            self::assertSame(2, $refusal->line);
            self::assertStringStartsWith(\sprintf('Ligne 2, zone Debit : montant illisible « %s »', $amount), $refusal->message);
        }
        self::assertStringStartsWith('Ligne 4, zone Credit : montant illisible « 1440;00 »', $this->refusalWith(2, ['Credit' => '1440;00'])->message);
    }

    public function testAnEntryWhoseLinesDoNotFollowEachOtherCannotBeRead(): void
    {
        $rows = $this->rows();
        [$rows[1], $rows[3]] = [$rows[3], $rows[1]];
        $refusal = $this->refusal($this->text($rows));

        self::assertSame(4, $refusal->line);
        self::assertSame('Ligne 4 : l’écriture 1 du journal AC reprend ici après d’autres écritures ; les lignes d’une écriture se suivent.', $refusal->message);
    }

    public function testAnEntryCarriesOneDate(): void
    {
        $refusal = $this->refusalWith(1, ['EcritureDate' => '20260402']);

        self::assertSame(3, $refusal->line);
        self::assertSame('Ligne 3, zone EcritureDate : l’écriture 1 du journal AC est datée du 01/04/2026 sur sa première ligne ; une écriture n’a qu’une date.', $refusal->message);
    }

    public function testMoreThanTenThousandEntriesAreRefused(): void
    {
        $rows = [];
        for ($i = 1; $i <= 10_001; ++$i) {
            $rows[] = $this->row(['EcritureNum' => (string) $i, 'CompteNum' => '60100000', 'Debit' => '1,00', 'Credit' => '0,00']);
            $rows[] = $this->row(['EcritureNum' => (string) $i, 'CompteNum' => '40100000', 'Debit' => '0,00', 'Credit' => '1,00']);
        }

        self::assertSame('Le fichier compte 10 001 écritures ; Peyra en lit 10 000 au plus. Exportez de Sage l’exercice de la mission seul.', str_replace(["\u{202F}", "\u{A0}"], ' ', $this->refusal($this->text($rows))->message));
    }

    public function testSeparatorsCharacterSetsAndTheFirstLinesCaseAreTolerated(): void
    {
        $pipe = $this->file($this->text($this->rows(), '|'));
        self::assertSame('|', $pipe->separator);
        self::assertCount(2, $pipe->entries);
        $semicolon = $this->file($this->text($this->rows(), ';'));
        self::assertSame(';', $semicolon->separatorLabel());
        self::assertCount(2, $semicolon->entries);

        $bom = $this->file("\u{FEFF}".$this->text($this->rows()));
        self::assertSame('UTF-8', $bom->encoding);
        self::assertSame('AC', $bom->entries[0]->journal);

        // Windows-1252, not ISO 8859-15: 0x80 is « € », 0x9C « œ », 0x92 « ’ ».
        $rows = $this->rows();
        $rows[0][10] = 'Cœur d’œuvre 1 200 €';
        $windows = $this->file((string) mb_convert_encoding($this->text($rows), 'Windows-1252', 'UTF-8'));
        self::assertSame('Windows-1252', $windows->encoding);
        self::assertSame('Cœur d’œuvre 1 200 €', $windows->entries[0]->label);
        self::assertSame('Règlement Faure', $windows->entries[1]->label);

        $upper = $this->file($this->text($this->rows(), header: array_map(strtoupper(...), FecFormat::COLUMNS)));
        self::assertCount(2, $upper->entries);
    }

    public function testZonesEnclosedInDoubleQuotesAreRead(): void
    {
        // As a spreadsheet saves CSV: every zone quoted, a separator and a doubled quote inside a label.
        $quote = static fn (array $zones): string => implode(';', array_map(static fn (string $zone): string => '"'.str_replace('"', '""', $zone).'"', $zones));
        $rows = $this->rows();
        $rows[0][10] = 'Facture Faure; vis 12"';
        $lines = [$quote(FecFormat::COLUMNS), ...array_map($quote, $rows)];
        $file = $this->file(implode("\r\n", $lines)."\r\n");

        self::assertSame(';', $file->separator);
        self::assertCount(2, $file->entries);
        self::assertSame('Facture Faure; vis 12"', $file->entries[0]->label);
        self::assertSame(144_000, $file->entries[0]->debit()->cents);
        self::assertSame('40100000', $file->entries[0]->lines[2]->account);

        // A label that only opens a quote, in a file that encloses nothing: read as it is.
        $rows = $this->rows();
        $rows[0][10] = '"Faure';
        self::assertSame('"Faure', $this->file($this->text($rows, ';'))->entries[0]->label);
    }

    public function testZonesBeyondTheEighteenAreIgnoredAndNamed(): void
    {
        $rows = array_map(static fn (array $row): array => [...$row, 'BNC', ''], $this->rows());
        $file = $this->file($this->text($rows, header: [...FecFormat::COLUMNS, 'Regime', 'DateRglt']));

        self::assertSame(['Regime', 'DateRglt'], $file->ignoredZones);
        self::assertSame(144_000, $file->entries[0]->debit()->cents);
    }

    public function testMontantAndSensReplaceDebitAndCredit(): void
    {
        $header = FecFormat::SIGNED_COLUMNS;
        $rows = [];
        foreach ($this->rows() as $index => $row) {
            [$debit, $credit] = [$row[11], $row[12]];
            $row[11] = '0,00' === $credit ? $debit : $credit;
            $row[12] = ['D', '+', 'c', '+1', '-'][$index];
            $rows[] = $row;
        }
        $file = $this->file($this->text($rows, header: $header));

        self::assertTrue($file->entries[0]->isBalanced());
        self::assertSame(144_000, $file->entries[0]->lines[2]->credit->cents);
        self::assertSame(144_000, $file->entries[1]->lines[0]->debit->cents);
        self::assertTrue($file->entries[1]->isBalanced());

        $rows[0][12] = 'X';
        $refusal = $this->refusal($this->text($rows, header: $header));
        self::assertSame('Ligne 2, zone Sens : sens illisible « X » (attendu D ou C, + ou -).', $refusal->message);
    }

    public function testAmountsDatesAndEmptyZonesAreReadLeniently(): void
    {
        $rows = $this->rows();
        $rows[0][11] = '1200.00';                 // decimal point
        $rows[1][11] = '240';                     // no decimals
        $rows[2][11] = '';                        // empty side read as zero
        $rows[2][12] = '1440,00+';                // a sign closing the figure
        foreach ([0, 1, 2] as $index) {
            $rows[$index][3] = '01/04/2026';      // JJ/MM/AAAA
            $rows[$index][9] = '';                // PieceDate
            $rows[$index][15] = '';               // ValidDate
        }
        $rows[3][3] = $rows[4][3] = '2026-04-30';  // AAAA-MM-JJ
        $rows[3][5] = '';                         // CompteLib
        $file = $this->file($this->text($rows));

        self::assertSame([120_000, 24_000, 0], array_map(static fn ($line): int => $line->debit->cents, $file->entries[0]->lines));
        self::assertSame(144_000, $file->entries[0]->lines[2]->credit->cents);
        self::assertSame('2026-04-01', $file->entries[0]->date->format('Y-m-d'));
        self::assertSame('2026-04-30', $file->entries[1]->date->format('Y-m-d'));
        self::assertSame('', $file->entries[1]->lines[0]->accountLabel);
    }

    public function testALineIsNettedOnOneSideAndALineAtZeroIsDropped(): void
    {
        $rows = $this->rows();
        $rows[0][11] = '1300,00';
        $rows[0][12] = '100,00';                  // 1 300 - 100 = 1 200 at the debit
        $rows[4][11] = '-1440,00';
        $rows[4][12] = '0,00';                    // a negative debit is a credit
        array_splice($rows, 1, 0, [$this->row(['CompteNum' => '62600000', 'Debit' => '0,00', 'Credit' => '0,00'])]);
        $file = $this->file($this->text($rows));

        self::assertCount(3, $file->entries[0]->lines);
        self::assertSame([120_000, 0], [$file->entries[0]->lines[0]->debit->cents, $file->entries[0]->lines[0]->credit->cents]);
        self::assertSame([4, 5], [$file->entries[0]->lines[1]->line, $file->entries[0]->lines[2]->line]);
        self::assertSame([0, 144_000], [$file->entries[1]->lines[1]->debit->cents, $file->entries[1]->lines[1]->credit->cents]);
        self::assertTrue($file->entries[1]->isBalanced());
    }

    public function testASage100DialectWrittenByHand(): void
    {
        $text = implode("\r\n", [
            implode("\t", FecFormat::COLUMNS),
            "RAN\tReports à nouveau\t1\t20260101\t51220000\tBanque\t\t\tAN-2026-001\t20260101\tÀ-nouveaux au 01/01/2026\t5000,00\t0,00\t\t\t20260105\t\t",
            "RAN\tReports à nouveau\t1\t20260101\t10130000\tCapital\t\t\tAN-2026-001\t20260101\tÀ-nouveaux au 01/01/2026\t0,00\t5000,00\t\t\t20260105\t\t",
            "AC\tAchats\t2\t20260401\t60140000\tAchats de quincaillerie\t\t\tF26-0118\t20260401\tFacture Faure\t628,00\t0,00\t\t\t20260410\t\t",
            "AC\tAchats\t2\t20260401\t40100000\tFournisseurs\t401FAUR\tQuincaillerie Faure\tF26-0118\t20260401\tFacture Faure\t0,00\t628,00\t\t\t20260410\t\t",
        ])."\r\n";
        $file = $this->file((string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8'));

        self::assertSame(['Windows-1252', 'tabulation', 2, 4], [$file->encoding, $file->separatorLabel(), \count($file->entries), $file->lineCount()]);
        self::assertSame(['RAN', 'Reports à nouveau', 'À-nouveaux au 01/01/2026'], [$file->entries[0]->journal, $file->entries[0]->journalLabel, $file->entries[0]->label]);
        self::assertSame(['60140000', '401FAUR'], [$file->entries[1]->lines[0]->account, $file->entries[1]->lines[1]->auxiliary]);
    }

    public function testASage50DialectWrittenByHand(): void
    {
        $text = "\u{FEFF}".implode("\r\n", [
            implode('|', FecFormat::COLUMNS),
            'AN|À-nouveaux|1|20260101|512200|Banque|||AN-2026-001|20260101|À-nouveaux au 01/01/2026|5000,00|0,00|||20260105||',
            'AN|À-nouveaux|1|20260101|101300|Capital|||AN-2026-001|20260101|À-nouveaux au 01/01/2026|0,00|5000,00|||20260105||',
            'AC|Achats|2|20260401|601400|Achats de quincaillerie|||F26-0118|20260401|Facture Faure|628,00|0,00|||20260410||',
            'AC|Achats|2|20260401|401000|Fournisseurs|401FAUR|Quincaillerie Faure|F26-0118|20260401|Facture Faure|0,00|628,00|||20260410||',
        ])."\r\n";
        $file = $this->file($text);

        self::assertSame(['UTF-8', '|', 2], [$file->encoding, $file->separator, \count($file->entries)]);
        self::assertSame('AN', $file->entries[0]->journal);
        self::assertSame('601400', $file->entries[1]->lines[0]->account);
    }

    public function testEntriesAreRegroupedByJournalDayAndPieceWhenThatAloneBalancesThem(): void
    {
        // Each line numbered on its own: no entry balances; by journal, day and piece all do.
        $rows = $this->rows();
        foreach ($rows as $index => $row) {
            $rows[$index][2] = (string) ($index + 1);
        }
        $file = $this->file($this->text($rows));

        self::assertTrue($file->regrouped);
        self::assertCount(2, $file->entries);
        self::assertSame(['1', 'F-001', 3], [$file->entries[0]->number, $file->entries[0]->piece, \count($file->entries[0]->lines)]);
        self::assertSame(['4', 'VIR-001', 2], [$file->entries[1]->number, $file->entries[1]->piece, \count($file->entries[1]->lines)]);
        self::assertTrue($file->entries[0]->isBalanced() && $file->entries[1]->isBalanced());

        // The regrouping that leaves one entry unbalanced is not read: the entries stay as numbered.
        $rows[4][12] = '1400,00';
        $kept = $this->file($this->text($rows));
        self::assertFalse($kept->regrouped);
        self::assertCount(5, $kept->entries);
    }

    public function testEntriesAreNotRegroupedWhenLessThanHalfAreUnbalanced(): void
    {
        // Three entries, one unbalanced: it stays as it is, for the deposit to set it aside.
        $rows = [...$this->rows(), ...array_map(static function (array $row): array {
            $row[2] = '3';
            $row[3] = '20260415';

            return $row;
        }, \array_slice($this->rows(), 3))];
        $rows[5][11] = '1000,00';
        $file = $this->file($this->text($rows));

        self::assertFalse($file->regrouped);
        self::assertSame([true, true, false], array_map(static fn (SageFecEntry $entry): bool => $entry->isBalanced(), $file->entries));
    }

    public function testEntriesWithTwoDatesAreReadRegroupedWhenTheRegroupingBalancesThem(): void
    {
        // One number for the month's two entries (a folio): read by journal, day and piece.
        $rows = $this->rows();
        $rows[3][2] = $rows[4][2] = '1';
        $rows[3][0] = $rows[4][0] = 'AC';
        $file = $this->file($this->text($rows));

        self::assertTrue($file->regrouped);
        self::assertCount(2, $file->entries);
    }

    /**
     * The generated exports (tests/Fixtures/Sage/generer.py): the template's FEC - 239 entries, 729
     * lines, the opening balance first - then the student's entries of April.
     */
    public function testTheSage100ExportOfTheRightAnswerIsRead(): void
    {
        $file = $this->fixture('sage100-vasseur-avril-juste.txt');

        self::assertSame(['Windows-1252', 'tabulation', false, [], 244, 744], [$file->encoding, $file->separatorLabel(), $file->regrouped, $file->ignoredZones, \count($file->entries), $file->lineCount()]);
        self::assertSame(['2026-01-01', '2026-04-08'], [$file->firstDay->format('Y-m-d'), $file->lastDay->format('Y-m-d')]);
        self::assertSame([], array_filter($file->entries, static fn (SageFecEntry $entry): bool => !$entry->isBalanced()));
        $opening = $file->entries[0];
        self::assertSame(['RAN', 'Reports à nouveau', '1', 'AN-2026-001', 67], [$opening->journal, $opening->journalLabel, $opening->number, $opening->piece, \count($opening->lines)]);
        self::assertSame(45_926_031, $opening->debit()->cents);
        self::assertSame(['20500000', 'Logiciels'], [$opening->lines[0]->account, $opening->lines[0]->label]);
        self::assertSame(['F26-0118', 'FT-2604-31022', 'FM-2026-0158', 'FA-2604-0131', 'DEL-2026-0016'], array_map(static fn (SageFecEntry $entry): string => $entry->piece, \array_slice($file->entries, 239)));
        self::assertSame(['AC', '240', '60140000', '401FAUR', 75_360], [$file->entries[239]->journal, $file->entries[239]->number, $file->entries[239]->lines[0]->account, $file->entries[239]->lines[2]->auxiliary, $file->entries[239]->lines[2]->credit->cents]);
    }

    public function testTheSage100ExportWithMistakesHasOneUnbalancedEntry(): void
    {
        $file = $this->fixture('sage100-vasseur-avril-erreurs.txt');

        self::assertCount(245, $file->entries);
        self::assertFalse($file->regrouped);
        $unbalanced = array_values(array_filter($file->entries, static fn (SageFecEntry $entry): bool => !$entry->isBalanced()));
        self::assertCount(1, $unbalanced);
        self::assertSame(['DEL-2026-0016', 288_000, 280_000], [$unbalanced[0]->piece, $unbalanced[0]->debit()->cents, $unbalanced[0]->credit()->cents]);
    }

    public function testTheHalfDoneExportCarriesTwoInvoicesOfFive(): void
    {
        $file = $this->fixture('sage100-vasseur-avril-moitie.txt');

        self::assertSame(['F26-0118', 'FT-2604-31022'], array_map(static fn (SageFecEntry $entry): string => $entry->piece, \array_slice($file->entries, 239)));
    }

    public function testTheSage50ExportIsRead(): void
    {
        $file = $this->fixture('sage50-vasseur-avril-juste.txt');

        self::assertSame(['UTF-8', '|', 244, 744], [$file->encoding, $file->separator, \count($file->entries), $file->lineCount()]);
        self::assertSame(['AN', '205000'], [$file->entries[0]->journal, $file->entries[0]->lines[0]->account]);
        self::assertSame('AC', $file->entries[239]->journal);
    }

    public function testTheExportOfAnotherYearIsReadWithItsDays(): void
    {
        $file = $this->fixture('sage100-vasseur-exercice-2025.txt');

        self::assertCount(244, $file->entries);
        self::assertSame(['2025-01-01', '2025-04-08'], [$file->firstDay->format('Y-m-d'), $file->lastDay->format('Y-m-d')]);
    }

    public function testTheBalanceExportIsRefusedAsABalance(): void
    {
        $bytes = (string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/Sage/sage100-vasseur-balance-avril.csv');
        $refusal = SageFecReading::read($bytes, 'sage100-vasseur-balance-avril.csv');

        self::assertInstanceOf(SageFecRefusal::class, $refusal);
        self::assertStringStartsWith('Ce fichier ressemble à une balance ou à un grand livre', $refusal->message);
    }

    private function fixture(string $name): SageFecFile
    {
        $file = SageFecReading::read((string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/Sage/'.$name), $name);
        self::assertInstanceOf(SageFecFile::class, $file, $file instanceof SageFecRefusal ? $file->message : '');

        return $file;
    }

    private function file(string $bytes): SageFecFile
    {
        $file = SageFecReading::read($bytes, 'sage.txt');
        self::assertInstanceOf(SageFecFile::class, $file, $file instanceof SageFecRefusal ? $file->message : '');

        return $file;
    }

    private function refusal(string $bytes): SageFecRefusal
    {
        $refusal = SageFecReading::read($bytes, 'sage.txt');
        self::assertInstanceOf(SageFecRefusal::class, $refusal);

        return $refusal;
    }

    /** @param array<string, string> $zones */
    private function refusalWith(int $index, array $zones): SageFecRefusal
    {
        $rows = $this->rows();
        foreach ($zones as $name => $value) {
            $rows[$index][(int) array_search($name, FecFormat::COLUMNS, true)] = $value;
        }

        return $this->refusal($this->text($rows));
    }

    /**
     * The purchase F-001 (lines 2 to 4) and its payment VIR-001 (lines 5 and 6).
     *
     * @return list<list<string>>
     */
    private function rows(): array
    {
        return [
            $this->row(['CompteNum' => '60140000', 'CompteLib' => 'Achats de quincaillerie', 'Debit' => '1200,00', 'Credit' => '0,00']),
            $this->row(['CompteNum' => '44566000', 'CompteLib' => 'TVA déductible', 'Debit' => '240,00', 'Credit' => '0,00']),
            $this->row(['CompteNum' => '40100000', 'CompteLib' => 'Fournisseurs', 'CompAuxNum' => '401FAUR', 'CompAuxLib' => 'Faure SA', 'Debit' => '0,00', 'Credit' => '1440,00']),
            $this->row(['JournalCode' => 'BQ', 'JournalLib' => 'Banque', 'EcritureNum' => '2', 'EcritureDate' => '20260430', 'CompteNum' => '40100000', 'CompteLib' => 'Fournisseurs', 'CompAuxNum' => '401FAUR', 'CompAuxLib' => 'Faure SA', 'PieceRef' => 'VIR-001', 'PieceDate' => '20260430', 'EcritureLib' => 'Règlement Faure', 'Debit' => '1440,00', 'Credit' => '0,00']),
            $this->row(['JournalCode' => 'BQ', 'JournalLib' => 'Banque', 'EcritureNum' => '2', 'EcritureDate' => '20260430', 'CompteNum' => '51200000', 'CompteLib' => 'Banque', 'PieceRef' => 'VIR-001', 'PieceDate' => '20260430', 'EcritureLib' => 'Règlement Faure', 'Debit' => '0,00', 'Credit' => '1440,00']),
        ];
    }

    /**
     * @param array<string, string> $zones
     *
     * @return list<string>
     */
    private function row(array $zones): array
    {
        $defaults = [
            'JournalCode' => 'AC', 'JournalLib' => 'Achats', 'EcritureNum' => '1', 'EcritureDate' => '20260401',
            'CompteNum' => '', 'CompteLib' => '', 'CompAuxNum' => '', 'CompAuxLib' => '', 'PieceRef' => 'F-001',
            'PieceDate' => '20260401', 'EcritureLib' => 'Facture Faure', 'Debit' => '0,00', 'Credit' => '0,00',
            'EcritureLet' => '', 'DateLet' => '', 'ValidDate' => '20260410', 'Montantdevise' => '', 'Idevise' => '',
        ];

        return array_values([...$defaults, ...$zones]);
    }

    /**
     * @param list<list<string>> $rows
     * @param list<string>       $header
     */
    private function text(array $rows, string $separator = "\t", array $header = FecFormat::COLUMNS): string
    {
        return implode("\r\n", [implode($separator, $header), ...array_map(static fn (array $row): string => implode($separator, $row), $rows)])."\r\n";
    }
}
