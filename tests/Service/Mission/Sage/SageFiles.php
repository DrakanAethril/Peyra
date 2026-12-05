<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Enum\Accounting\JournalType;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Mission\Sage\DossierPlan;
use App\Service\Mission\Sage\DossierPlanAccount;
use App\Service\Mission\Sage\DossierPlanExercise;
use App\Service\Mission\Sage\DossierPlanJournal;
use App\Service\Mission\Sage\DossierPlanThirdParty;
use App\Service\Mission\Sage\SageFecEntry;
use App\Service\Mission\Sage\SageFecFile;
use App\Service\Mission\Sage\SageFecLine;
use App\Service\Mission\Sage\SageFecReading;
use App\Service\Mission\Sage\SageFecRefusal;
use App\Service\Shared\Money;

/**
 * Sage exports and a small dossier written by hand for the deposit's rules, and the imitated
 * exports of tests/Fixtures/Sage read as the deposit reads them.
 */
final class SageFiles
{
    /**
     * An entry: each line is [CompteNum, CompAuxNum, debit in cents, credit in cents, CompAuxLib?, CompteLib?].
     *
     * @param list<array{0: string, 1: string, 2: int, 3: int, 4?: string, 5?: string}> $lines
     */
    public static function entry(string $journal, string $day, string $piece, array $lines, string $journalLabel = ''): SageFecEntry
    {
        $read = [];
        foreach ($lines as $position => $line) {
            $read[] = new SageFecLine($position + 2, $line[0], $line[5] ?? '', $line[1], $line[4] ?? '', 'Libellé '.$piece, Money::cents($line[2]), Money::cents($line[3]));
        }

        return new SageFecEntry($journal, $journalLabel, '1', new \DateTimeImmutable($day), $piece, 'Écriture '.$piece, 2, $read);
    }

    public static function file(SageFecEntry ...$entries): SageFecFile
    {
        $days = array_map(static fn (SageFecEntry $entry): string => $entry->date->format('Y-m-d'), $entries);
        sort($days);

        return new SageFecFile(array_values($entries), false, new \DateTimeImmutable($days[0]), new \DateTimeImmutable($days[\count($days) - 1]), "\t", 'UTF-8', []);
    }

    /** One of the imitated exports of tests/Fixtures/Sage. */
    public static function fixture(string $name): SageFecFile
    {
        $read = SageFecReading::read((string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/Sage/'.$name), $name);
        if ($read instanceof SageFecRefusal) {
            throw new \LogicException($read->message);
        }

        return $read;
    }

    /**
     * A small dossier: 401000 and 401100, 411000 collective, the VAT and purchase accounts, 601100
     * and 6011000 (one root for two), 455100, two banks; Scierie du Haut-Forez F0001 (401SCIE), Quincaillerie
     * Faure F0002 (401FAUR), Bâtir Loire Habitat C0003 (411BATI); ACH, VTE, BQ1 on 512100, BQ2 on
     * 512200, OD, AN; the exercise 2025 closed, 2026 open with January closed.
     */
    public static function plan(): DossierPlan
    {
        $accounts = [];
        foreach (['101300', '401000', '401100', '411000', '445660', '455100', '512100', '512200', '601000', '601100', '6011000', '601400', '607000', '622000', '622600', '626000'] as $number) {
            $accounts[] = new DossierPlanAccount($number, 'Compte '.$number, \in_array($number, ['401000', '411000'], true), str_starts_with($number, '4'));
        }
        $exercise = DemoDossierPlan::exercise(2026, false);
        $periods = $exercise->periods;
        $periods[0]['closed'] = true;

        return new DossierPlan(
            $accounts,
            [
                new DossierPlanThirdParty('F0001', '401SCIE', 'Scierie du Haut-Forez', ThirdPartyKind::Supplier, '401000'),
                new DossierPlanThirdParty('F0002', '401FAUR', 'Quincaillerie Faure', ThirdPartyKind::Supplier, '401000'),
                new DossierPlanThirdParty('C0003', '411BATI', 'Bâtir Loire Habitat', ThirdPartyKind::Customer, '411000'),
            ],
            [
                new DossierPlanJournal('ACH', 'Achats', JournalType::Purchases, null),
                new DossierPlanJournal('VTE', 'Ventes', JournalType::Sales, null),
                new DossierPlanJournal('BQ1', 'Crédit Coopératif', JournalType::Bank, '512100'),
                new DossierPlanJournal('BQ2', 'Banque Populaire', JournalType::Bank, '512200'),
                new DossierPlanJournal('OD', 'Opérations diverses', JournalType::General, null),
                new DossierPlanJournal('AN', 'À-nouveaux', JournalType::Opening, null),
            ],
            [DemoDossierPlan::exercise(2025, true), new DossierPlanExercise('2026', $exercise->startsOn, $exercise->endsOn, false, $periods)],
        );
    }
}
