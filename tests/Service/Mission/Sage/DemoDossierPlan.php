<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Enum\Accounting\JournalType;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Dossier\Demo\DemoEntryFile;
use App\Service\Dossier\PeriodPlan;
use App\Service\Mission\AnswerKey\AnswerKeyReading;
use App\Service\Mission\Sage\DossierPlan;
use App\Service\Mission\Sage\DossierPlanAccount;
use App\Service\Mission\Sage\DossierPlanExercise;
use App\Service\Mission\Sage\DossierPlanJournal;
use App\Service\Mission\Sage\DossierPlanThirdParty;
use Symfony\Component\Yaml\Yaml;

/**
 * A student's copy of Menuiserie Vasseur as a Sage deposit reads it, built without a database from
 * the demonstration's own files: the PCG 2026 copied at six digits plus fixtures/demo/accounts.yaml,
 * its 59 third parties and seven journals, the exercise 2025 closed and 2026 open, month by month -
 * and, as the copy's entries, those of fixtures/demo/entries.yaml (the opening balance and the
 * first quarter), ids from 1 in the file's order.
 *
 * @phpstan-import-type EntryRow from AnswerKeyReading
 */
final class DemoDossierPlan
{
    public static function plan(): DossierPlan
    {
        $root = self::root();
        $accounts = [];
        $chart = (new ReferenceCharts($root.'/fixtures/pcg'))->get('pcg-2026') ?? throw new \LogicException('PCG 2026 missing.');
        foreach ($chart->copiedAccounts() as $reference) {
            $number = $reference->dossierNumber();
            $accounts[$number] = new DossierPlanAccount($number, $reference->label, AccountNumber::isCollectiveByDefault($number), AccountNumber::isLettrableByDefault($number));
        }
        foreach (self::yaml('accounts.yaml', 'accounts') as $row) {
            $number = self::text($row, 'number');
            $accounts[$number] = new DossierPlanAccount(
                $number,
                self::text($row, 'label'),
                \is_bool($row['collective'] ?? null) ? $row['collective'] : AccountNumber::isCollectiveByDefault($number),
                \is_bool($row['lettrable'] ?? null) ? $row['lettrable'] : AccountNumber::isLettrableByDefault($number),
            );
        }

        $thirdParties = [];
        foreach (self::yaml('third_parties.yaml', 'third_parties') as $row) {
            $thirdParties[] = new DossierPlanThirdParty(
                self::text($row, 'code'),
                '' === self::text($row, 'auxiliary') ? null : self::text($row, 'auxiliary'),
                self::text($row, 'name'),
                ThirdPartyKind::from(self::text($row, 'kind')),
                '' === self::text($row, 'account') ? null : self::text($row, 'account'),
            );
        }

        $journals = [];
        foreach (self::yaml('journals.yaml', 'journals') as $row) {
            $journals[] = new DossierPlanJournal(
                self::text($row, 'code'),
                self::text($row, 'label'),
                JournalType::from(self::text($row, 'type')),
                '' === self::text($row, 'counterpart') ? null : self::text($row, 'counterpart'),
            );
        }

        return new DossierPlan(array_values($accounts), $thirdParties, $journals, [self::exercise(2025, true), self::exercise(2026, false)]);
    }

    /** @return array<int, EntryRow> */
    public static function copy(): array
    {
        $entries = [];
        foreach (DemoEntryFile::read(self::root().'/fixtures/demo/entries.yaml')->entries as $index => $entry) {
            $draft = $entry['draft'];
            $entries[$index + 1] = [
                'journal' => $draft->journal,
                'date' => ($draft->date ?? throw new \LogicException('An entry has its date.'))->format('Y-m-d'),
                'document' => $draft->document,
                'label' => $draft->label,
                'state' => $entry['validated'] ? 'validated' : 'draft',
                'lines' => array_map(static fn ($line): array => [
                    'account' => $line->account,
                    'thirdParty' => '' === $line->thirdParty ? null : $line->thirdParty,
                    'label' => $line->label,
                    'debit' => $line->debit->cents,
                    'credit' => $line->credit->cents,
                ], $draft->lines),
            ];
        }

        return $entries;
    }

    public static function exercise(int $year, bool $closed): DossierPlanExercise
    {
        $start = new \DateTimeImmutable($year.'-01-01');
        $end = new \DateTimeImmutable($year.'-12-31');

        return new DossierPlanExercise(
            (string) $year,
            $start,
            $end,
            $closed,
            array_map(static fn (array $bounds): array => ['start' => $bounds[0], 'end' => $bounds[1], 'closed' => $closed], PeriodPlan::monthly($start, $end)),
        );
    }

    /** @return list<array<mixed>> */
    private static function yaml(string $file, string $key): array
    {
        $data = Yaml::parseFile(self::root().'/fixtures/demo/'.$file);
        $rows = \is_array($data) ? ($data[$key] ?? null) : null;
        if (!\is_array($rows)) {
            throw new \LogicException($file.' has no list « '.$key.' ».');
        }

        return array_values(array_filter($rows, \is_array(...)));
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return \is_scalar($value) ? (string) $value : '';
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }
}
