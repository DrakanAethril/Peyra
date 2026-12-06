<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Service\Accounting\Fec\FecFormat;
use App\Service\Accounting\Fec\Import\FecImport;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The reading of a FEC exported by Sage 100 Comptabilité or Sage 50 (lot 8, step 8.1, conception
 * § 15): lenient on the form, strict on the amounts. A pure function over the file's bytes; it
 * leaves FecReader and FecConformity as they are (the leniency is Sage's, not the FEC's).
 *
 * - **Refused whole**, with a sentence that says what to export from Sage: empty, no entry; a first
 *   line that does not name the eighteen zones - a balance or a general ledger recognised by one of
 *   « Solde », « Intitulé », « Cumul », « Report » with no JournalCode; a line whose number of zones
 *   differs from the first line's, whose JournalCode, EcritureNum or CompteNum is empty, whose
 *   EcritureDate, amount or sense cannot be read (line and zone named); an entry whose lines do not
 *   follow each other, or that carries two dates when the regrouping does not apply; more than
 *   FecImport::MAX_ENTRIES entries.
 * - **Tolerated**: tab, « | » or « ; » (the first one the first line uses), a zone enclosed in
 *   double quotes (a quote inside doubled, as a spreadsheet writes CSV); UTF-8 (its byte order
 *   mark dropped) or, when the bytes are not UTF-8, Windows-1252 (not ISO 8859-15: « € », « œ »,
 *   « ’ » differ); the first line's case; zones the eighteen do not name, ignored and named; Debit
 *   and Credit, or Montant and Sens (D or C, + or -, +1 or -1); a decimal comma or point, a sign
 *   opening or closing the figure, an empty amount read as zero; days « AAAAMMJJ », else
 *   « JJ/MM/AAAA » or « AAAA-MM-JJ »; PieceDate, ValidDate, CompteLib and the zones Peyra does not
 *   use left unread. A line's debit and credit are netted on one side; a line at zero is dropped
 *   without a word.
 * - **An entry is a journal and an EcritureNum**, its lines one after the other. When half of the
 *   entries so read or more are not balanced (or carry two dates), and the regrouping by journal,
 *   day and PieceRef balances every one, the regrouping is read and SageFecFile::$regrouped says so
 *   (Sage 100 checks the balance per journal only; how it numbers the FEC's entries could not be
 *   checked).
 */
final class SageFecReading
{
    private const string SAGE_EXPORT = 'dans Sage 100, exportez-le par Fichier › Exporter › Format Trésorerie Sage, Ciel et FEC, puis « Fichier des écritures comptables » ; dans Sage 50, exportez le fichier des écritures comptables (FEC)';

    private const array SENSES = ['d' => 1, 'c' => -1, '+' => 1, '-' => -1, '+1' => 1, '-1' => -1];

    public static function read(string $bytes, string $fileName): SageFecFile|SageFecRefusal
    {
        if (str_starts_with($bytes, "\u{FEFF}")) {
            $bytes = substr($bytes, 3);
        }
        $encoding = 'UTF-8';
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            $encoding = 'Windows-1252';
            $bytes = (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        $rows = [];
        foreach (preg_split('/\r\n|\n|\r/', $bytes) ?: [] as $index => $row) {
            if ('' !== trim($row)) {
                $rows[] = [$index + 1, $row];
            }
        }
        if ([] === $rows) {
            return new SageFecRefusal(\sprintf('Le fichier « %s » est vide.', $fileName));
        }

        $header = array_shift($rows)[1];
        $plain = self::plain($header);
        if (!str_contains($plain, 'journalcode') && 1 === preg_match('/\b(solde|intitule|cumul|report)\b/', $plain)) {
            return new SageFecRefusal('Ce fichier ressemble à une balance ou à un grand livre : ses comptes y sont totalisés et ses écritures perdues. Déposez le fichier des écritures comptables (FEC) : '.self::SAGE_EXPORT.'.', 1);
        }
        $separator = null;
        foreach (["\t", '|', ';'] as $candidate) {
            if (str_contains($header, $candidate)) {
                $separator = $candidate;
                break;
            }
        }
        $names = null === $separator ? [trim($header)] : self::zones($header, $separator, null);
        $positions = [];
        foreach ($names as $position => $name) {
            $positions[mb_strtolower($name)] ??= $position;
        }
        ['signed' => $signed, 'zones' => $zones, 'missing' => $missing] = self::columns($positions);
        if ([] !== $missing || null === $separator) {
            return self::notAFec($fileName, $missing);
        }
        $ignored = [];
        foreach ($names as $position => $name) {
            if ('' !== $name && !\in_array($position, $zones, true)) {
                $ignored[] = $name;
            }
        }

        $records = [];
        foreach ($rows as [$line, $row]) {
            $values = self::zones($row, $separator, \count($names));
            if (\count($values) !== \count($names)) {
                return new SageFecRefusal(\sprintf('Ligne %d : %d zones au lieu de %d, comme la première ligne. Exportez de nouveau le fichier depuis Sage, sans le retoucher dans un tableur.', $line, \count($values), \count($names)), $line);
            }
            $zone = static fn (string $name): string => $values[$zones[$name]];
            foreach (['JournalCode', 'EcritureNum', 'CompteNum'] as $required) {
                if ('' === $zone($required)) {
                    return new SageFecRefusal(\sprintf('Ligne %d, zone %s : la zone est vide.', $line, $required), $line);
                }
            }
            $date = self::day($zone('EcritureDate'));
            if (null === $date) {
                return new SageFecRefusal(\sprintf('Ligne %d, zone EcritureDate : date illisible « %s » (attendue AAAAMMJJ, JJ/MM/AAAA ou AAAA-MM-JJ).', $line, $zone('EcritureDate')), $line);
            }
            $net = self::net($zone, $signed, $line);
            if ($net instanceof SageFecRefusal) {
                return $net;
            }
            if ($net->isZero()) {
                continue;
            }
            $records[] = [
                'line' => $line, 'journal' => $zone('JournalCode'), 'journalLabel' => $zone('JournalLib'),
                'number' => $zone('EcritureNum'), 'date' => $date, 'piece' => $zone('PieceRef'),
                'label' => $zone('EcritureLib'), 'body' => new SageFecLine(
                    $line, $zone('CompteNum'), $zone('CompteLib'), $zone('CompAuxNum'), $zone('CompAuxLib'), $zone('EcritureLib'),
                    $net->isPositive() ? $net : Money::zero(), $net->isNegative() ? $net->negated() : Money::zero(),
                ),
            ];
        }

        $groups = [];
        $previous = null;
        foreach ($records as $record) {
            $key = $record['journal']."\0".$record['number'];
            if (isset($groups[$key]) && $previous !== $key) {
                return new SageFecRefusal(\sprintf('Ligne %d : l’écriture %s du journal %s reprend ici après d’autres écritures ; les lignes d’une écriture se suivent.', $record['line'], $record['number'], $record['journal']), $record['line']);
            }
            $groups[$key][] = $record;
            $previous = $key;
        }
        $groups = array_values($groups);
        if ([] === $groups) {
            return new SageFecRefusal(\sprintf('Le fichier « %s » ne contient aucune écriture.', $fileName));
        }

        $regrouped = false;
        $faulty = \count(array_filter($groups, static fn (array $group): bool => !self::balanced($group) || null !== self::secondDate($group)));
        if (2 * $faulty >= \count($groups)) {
            $byPiece = [];
            foreach ($records as $record) {
                $byPiece[$record['journal']."\0".$record['date']->format('Ymd')."\0".$record['piece']][] = $record;
            }
            if ([] === array_filter($byPiece, static fn (array $group): bool => !self::balanced($group))) {
                $groups = array_values($byPiece);
                $regrouped = true;
            }
        }
        if (!$regrouped) {
            foreach ($groups as $group) {
                $second = self::secondDate($group);
                if (null !== $second) {
                    return new SageFecRefusal(\sprintf('Ligne %d, zone EcritureDate : l’écriture %s du journal %s est datée du %s sur sa première ligne ; une écriture n’a qu’une date.', $second['line'], $second['number'], $second['journal'], FrenchFormat::date($group[0]['date'])), $second['line']);
                }
            }
        }
        if (\count($groups) > FecImport::MAX_ENTRIES) {
            return new SageFecRefusal(\sprintf('Le fichier compte %s écritures ; Peyra en lit %s au plus. Exportez de Sage l’exercice de la mission seul.', FrenchFormat::number(\count($groups)), FrenchFormat::number(FecImport::MAX_ENTRIES)));
        }

        $entries = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $entries[] = new SageFecEntry(
                $first['journal'], $first['journalLabel'], $first['number'], $first['date'], $first['piece'], $first['label'], $first['line'],
                array_map(static fn (array $record): SageFecLine => $record['body'], $group),
            );
        }
        $days = array_map(static fn (SageFecEntry $entry): \DateTimeImmutable => $entry->date, $entries);

        return new SageFecFile($entries, $regrouped, min($days), max($days), $separator, $encoding, $ignored);
    }

    /**
     * A line's zones, trimmed. A zone may be enclosed in double quotes, a quote inside doubled (a
     * file saved again from a spreadsheet, a separator inside a label): such a line is read as CSV,
     * unless that gives another count of zones than the first line's and the plain cut gives the
     * right one (a label that only opens a quote).
     *
     * @return list<string>
     */
    private static function zones(string $row, string $separator, ?int $expected): array
    {
        $plain = explode($separator, $row);
        if (str_contains($row, '"')) {
            $quoted = str_getcsv($row, $separator, '"', '');
            if (null === $expected || \count($quoted) === $expected || \count($plain) !== $expected) {
                $plain = $quoted;
            }
        }

        return array_map(static fn (?string $zone): string => trim((string) $zone), $plain);
    }

    /**
     * The positions of the eighteen zones - Debit and Credit, else Montant and Sens - and whether
     * they are signed; when the first line lacks some, the zones it lacks (of the closer set).
     *
     * @param array<string, int> $positions lower-cased name => first position
     *
     * @return array{signed: bool, zones: array<string, int>, missing: list<string>}
     */
    private static function columns(array $positions): array
    {
        $found = [];
        foreach ([[false, FecFormat::COLUMNS], [true, FecFormat::SIGNED_COLUMNS]] as [$signed, $columns]) {
            $zones = [];
            foreach ($columns as $column) {
                if (isset($positions[mb_strtolower($column)])) {
                    $zones[$column] = $positions[mb_strtolower($column)];
                }
            }
            $found[] = ['signed' => $signed, 'zones' => $zones, 'missing' => array_values(array_diff($columns, array_keys($zones)))];
        }

        return \count($found[1]['missing']) < \count($found[0]['missing']) ? $found[1] : $found[0];
    }

    /** @param list<string> $missing */
    private static function notAFec(string $fileName, array $missing): SageFecRefusal
    {
        $read = \count($missing) === \count(FecFormat::COLUMNS)
            ? 'elle n’en nomme aucune'
            : 'il y manque : '.implode(', ', $missing);

        return new SageFecRefusal(\sprintf(
            'La première ligne de « %s » doit nommer les dix-huit zones du FEC (%s) ; %s. Ce fichier n’est pas un FEC : %s.',
            $fileName,
            implode(', ', FecFormat::COLUMNS),
            $read,
            self::SAGE_EXPORT,
        ), 1);
    }

    /**
     * The line's debit less its credit, or the refusal that names the zone that cannot be read.
     *
     * @param \Closure(string): string $zone
     */
    private static function net(\Closure $zone, bool $signed, int $line): Money|SageFecRefusal
    {
        if (!$signed) {
            $debit = self::amount($zone('Debit'));
            $credit = self::amount($zone('Credit'));
            foreach (['Debit' => $debit, 'Credit' => $credit] as $name => $amount) {
                if (null === $amount) {
                    return self::unreadableAmount($line, $name, $zone($name));
                }
            }
            \assert(null !== $debit && null !== $credit);

            return $debit->minus($credit);
        }
        $amount = self::amount($zone('Montant'));
        if (null === $amount) {
            return self::unreadableAmount($line, 'Montant', $zone('Montant'));
        }
        if ($amount->isZero()) {
            return $amount;
        }
        $sense = self::SENSES[mb_strtolower($zone('Sens'))] ?? null;
        if (null === $sense) {
            return new SageFecRefusal(\sprintf('Ligne %d, zone Sens : sens illisible « %s » (attendu D ou C, + ou -).', $line, $zone('Sens')), $line);
        }

        return 1 === $sense ? $amount : $amount->negated();
    }

    private static function unreadableAmount(int $line, string $name, string $text): SageFecRefusal
    {
        return new SageFecRefusal(\sprintf('Ligne %d, zone %s : montant illisible « %s » (attendu sans séparateur de milliers, avec une virgule ou un point décimal et deux décimales au plus).', $line, $name, $text), $line);
    }

    /** An amount with a decimal comma or point (FecFormat::parseAmount otherwise), zero when empty, null when unreadable. */
    private static function amount(string $text): ?Money
    {
        if ('' === $text) {
            return Money::zero();
        }
        if (str_contains($text, '.')) {
            if (str_contains($text, ',')) {
                return null;
            }
            $text = str_replace('.', ',', $text);
        }

        return FecFormat::parseAmount($text);
    }

    /** « AAAAMMJJ », « JJ/MM/AAAA » or « AAAA-MM-JJ », or null for anything that is not a real day. */
    private static function day(string $text): ?\DateTimeImmutable
    {
        foreach (['/^\d{8}$/' => 'Ymd', '/^\d{2}\/\d{2}\/\d{4}$/' => 'd/m/Y', '/^\d{4}-\d{2}-\d{2}$/' => 'Y-m-d'] as $pattern => $format) {
            if (1 === preg_match($pattern, $text)) {
                $day = \DateTimeImmutable::createFromFormat('!'.$format, $text);

                return false === $day || $day->format($format) !== $text ? null : $day;
            }
        }

        return null;
    }

    /** The first line, lower-cased and without accents, to recognise a balance by its words. */
    private static function plain(string $text): string
    {
        return strtr(mb_strtolower($text), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    /** @param non-empty-list<array{body: SageFecLine, ...}> $group */
    private static function balanced(array $group): bool
    {
        $debit = Money::sum(array_map(static fn (array $record): Money => $record['body']->debit, $group));
        $credit = Money::sum(array_map(static fn (array $record): Money => $record['body']->credit, $group));

        return $debit->equals($credit);
    }

    /**
     * The first line of the group dated otherwise than its first line, or null.
     *
     * @template T of array{line: int, journal: string, number: string, date: \DateTimeImmutable, ...}
     *
     * @param non-empty-list<T> $group
     *
     * @return T|null
     */
    private static function secondDate(array $group): ?array
    {
        foreach ($group as $record) {
            if ($record['date'] != $group[0]['date']) {
                return $record;
            }
        }

        return null;
    }
}
