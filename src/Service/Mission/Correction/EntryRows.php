<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Service\Mission\AnswerKey\AnswerKeyReading;
use Doctrine\DBAL\Connection;

/**
 * A dossier's entries as the answer key reads them (AnswerKeys::entryRowsById(): the same rows, in
 * journal, date and id order, lines in their position order), in one query and no hydration - the
 * compared correction reads every copy of a class at once (step 2.11b). A test holds the two equal.
 *
 * @phpstan-import-type EntryRow from AnswerKeyReading
 */
final readonly class EntryRows
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array<int, EntryRow> */
    public function byId(Dossier $dossier): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT e.id, j.code AS journal, e.entry_date, e.document, e.label, e.state,
                    a.number AS account, t.code AS third_party, l.label AS line_label, l.debit, l.credit
               FROM entry e
               JOIN journal j ON j.id = e.journal_id
               LEFT JOIN entry_line l ON l.entry_id = e.id
               LEFT JOIN account a ON a.id = l.account_id
               LEFT JOIN third_party t ON t.id = l.third_party_id
              WHERE e.dossier_id = ?
              ORDER BY j.code, e.entry_date, e.id, l.position, l.id',
            [$dossier->getId()],
        );
        $entries = [];
        foreach ($rows as $row) {
            $id = (int) self::text($row['id']);
            $entries[$id] ??= [
                'journal' => self::text($row['journal']),
                'date' => substr(self::text($row['entry_date']), 0, 10),
                'document' => self::text($row['document']),
                'label' => self::text($row['label']),
                'state' => self::text($row['state']),
                'lines' => [],
            ];
            if (null !== $row['account']) {
                $entries[$id]['lines'][] = [
                    'account' => self::text($row['account']),
                    'thirdParty' => null === $row['third_party'] ? null : self::text($row['third_party']),
                    'label' => self::text($row['line_label']),
                    'debit' => (int) self::text($row['debit']),
                    'credit' => (int) self::text($row['credit']),
                ];
            }
        }

        return $entries;
    }

    /**
     * The numbers of the dossier's collective accounts, the only ones on which a Sage copy's third
     * party is compared (step 8.7).
     *
     * @return list<string>
     */
    public function collectiveAccounts(Dossier $dossier): array
    {
        return array_map(self::text(...), $this->connection->fetchFirstColumn('SELECT number FROM account WHERE dossier_id = ? AND collective = 1 ORDER BY number', [$dossier->getId()]));
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
