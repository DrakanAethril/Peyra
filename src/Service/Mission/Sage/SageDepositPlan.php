<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;
use App\Enum\Mission\SageSetAsideReason;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportEntry;
use App\Service\Accounting\Fec\Import\FecImportJournal;
use App\Service\Accounting\Fec\Import\FecImportLine;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;
use App\Service\Accounting\Ledger\EntryRules;
use App\Service\Mission\AnswerKey\AnswerKeyReading;
use App\Service\Shared\FrenchFormat;

/**
 * What a Sage deposit will do to the copy of the student's copy (lot 8, conception § 15), decided
 * before anything is written - a pure function over the file read, the copy's DossierPlan, the
 * teacher's decisions and the copy's entries:
 *
 * - **refused whole** when no entry of the file is in an open exercise of the dossier (« Les
 *   écritures de ce fichier vont du … au … ; le dossier attend l'exercice du … au … ») or when more
 *   than MAX_WRITTEN entries would be written;
 * - **set aside, named**: an entry that is not balanced, one a code of which has no correspondence,
 *   then - among the entries the start leaves to write - one dated outside the exercises, in a closed
 *   exercise or period, or that EntryRules refuses on the copy rebuilt in memory with what the
 *   deposit creates (SageRehearsal), the rule's sentence kept;
 * - the rest written, validated, in the file's order; created only the accounts, third parties
 *   and journals those entries use, with what they lean on (a third party's collective, a
 *   journal's counterpart).
 *
 * @phpstan-import-type EntryRow from AnswerKeyReading
 */
final readonly class SageDepositPlan
{
    public const int MAX_WRITTEN = 500;

    /**
     * @param list<SageCorrespondence>  $correspondences every code of the file
     * @param list<FecImportAccount>    $accounts        the accounts to create
     * @param list<FecImportThirdParty> $thirdParties    the third parties to create
     * @param list<FecImportJournal>    $journals        the journals to create
     * @param list<FecImportEntry>      $entries         the entries to write, validated
     * @param list<int>                 $present         the file's entries already in the dossier of departure, by index
     * @param list<int>                 $absent          the copy's entries the export does not carry, by id
     * @param list<SageSetAside>        $setAside        in the file's order
     */
    private function __construct(
        public array $correspondences,
        public array $accounts,
        public array $thirdParties,
        public array $journals,
        public array $entries,
        public array $present,
        public array $absent,
        public array $setAside,
    ) {
    }

    /**
     * @param list<SageDecision>   $decisions
     * @param array<int, EntryRow> $copy      the copy's entries, by id
     */
    public static function of(SageFecFile $file, DossierPlan $plan, array $decisions, array $copy): self|SageFecRefusal
    {
        $open = $plan->openExercises();
        $inOpen = false;
        foreach ($file->entries as $entry) {
            foreach ($open as $exercise) {
                $inOpen = $inOpen || ($exercise->contains($entry->date) && !$exercise->closed);
            }
        }
        if (!$inOpen) {
            return new SageFecRefusal(\sprintf(
                'Les écritures de ce fichier vont du %s au %s ; le dossier attend %s du %s au %s. Exportez depuis Sage l’exercice de la mission.',
                FrenchFormat::date($file->firstDay),
                FrenchFormat::date($file->lastDay),
                1 === \count($open) ? 'l’exercice' : 'les exercices',
                FrenchFormat::date($open[0]->startsOn),
                FrenchFormat::date($open[\count($open) - 1]->endsOn),
            ));
        }

        $correspondences = SageCorrespondenceRules::propose($file, $plan, $decisions);
        $byKey = [];
        foreach ($correspondences as $correspondence) {
            $byKey[$correspondence->kind->value]['#'.$correspondence->code] = $correspondence;
        }
        $find = static fn (SageCodeKind $kind, string $raw): SageCorrespondence => $byKey[$kind->value]['#'.SageCorrespondenceRules::key($kind, $raw)] ?? throw new \LogicException('Every code of the file has its correspondence.');

        /** @var array<int, SageSetAside> $setAside by index in the file */
        $setAside = [];
        $mapped = [];
        foreach ($file->entries as $index => $entry) {
            if (!$entry->isBalanced()) {
                $gap = $entry->debit()->minus($entry->credit());
                $setAside[$index] = new SageSetAside($entry, SageSetAsideReason::Unbalanced, \sprintf(
                    'L’écriture n’est pas équilibrée : écart de %s au %s.',
                    FrenchFormat::amount($gap->abs()),
                    $gap->isPositive() ? 'crédit' : 'débit',
                ));
                continue;
            }
            $journal = $find(SageCodeKind::Journal, $entry->journal);
            $missing = null === $journal->target ? $journal : null;
            $lines = [];
            foreach ($entry->lines as $line) {
                $account = $find(SageCodeKind::Account, $line->account);
                $missing ??= null === $account->target ? $account : null;
                $thirdParty = '' === SageCorrespondenceRules::key(SageCodeKind::ThirdParty, $line->auxiliary) ? null : $find(SageCodeKind::ThirdParty, $line->auxiliary);
                $missing ??= null !== $thirdParty && null === $thirdParty->target ? $thirdParty : null;
                $lines[] = new FecImportLine($line->line, $account->target ?? '', $thirdParty->target ?? '', self::cut($line->label, EntryRules::LABEL_MAX), $line->debit, $line->credit);
            }
            if (null !== $missing) {
                $setAside[$index] = new SageSetAside($entry, SageSetAsideReason::NoCorrespondence, \sprintf(
                    '%s %s n’a pas de correspondance dans le dossier : %s',
                    match ($missing->kind) {
                        SageCodeKind::Account => 'Le compte',
                        SageCodeKind::ThirdParty => 'Le tiers',
                        SageCodeKind::Journal => 'Le journal',
                    },
                    $missing->code,
                    $missing->reason ?? '',
                ));
                continue;
            }
            $mapped[$index] = new FecImportEntry($journal->target ?? '', $entry->date, self::oneLine($entry->piece), self::cut($entry->label, EntryRules::LABEL_MAX), $lines, $entry->line);
        }

        $split = SageStartMatch::split($mapped, $copy, $plan);

        $rehearsal = new SageRehearsal($plan);
        foreach ($correspondences as $correspondence) {
            if ($correspondence->creation instanceof FecImportAccount) {
                $rehearsal->addAccount($correspondence->creation);
            }
        }
        foreach ($correspondences as $correspondence) {
            if ($correspondence->creation instanceof FecImportJournal) {
                $rehearsal->addJournal($correspondence->creation);
            } elseif ($correspondence->creation instanceof FecImportThirdParty) {
                $rehearsal->addThirdParty($correspondence->creation);
            }
        }

        $written = [];
        foreach ($split->added as $index) {
            $entry = $mapped[$index];
            $exercise = $plan->exerciseAt($entry->date);
            $day = $entry->date->format('Y-m-d');
            $period = null;
            foreach (null === $exercise ? [] : $exercise->periods as $bounds) {
                if ($day >= $bounds['start']->format('Y-m-d') && $day <= $bounds['end']->format('Y-m-d')) {
                    $period = $bounds;
                }
            }
            $source = $file->entries[$index];
            if (null === $exercise) {
                $setAside[$index] = new SageSetAside($source, SageSetAsideReason::OutsideExercises, \sprintf('Le %s n’est dans aucun exercice du dossier.', FrenchFormat::date($entry->date)));
            } elseif ($exercise->closed) {
                $setAside[$index] = new SageSetAside($source, SageSetAsideReason::ClosedPeriod, \sprintf('L’exercice %s est clos : il ne prend plus d’écriture.', $exercise->code));
            } elseif (null !== $period && $period['closed']) {
                $setAside[$index] = new SageSetAside($source, SageSetAsideReason::ClosedPeriod, \sprintf('La période du %s au %s est close : elle ne prend plus d’écriture.', FrenchFormat::date($period['start']), FrenchFormat::date($period['end'])));
            } elseif ([] !== ($errors = $rehearsal->entryErrors($entry))) {
                $setAside[$index] = new SageSetAside($source, SageSetAsideReason::Refused, implode(' ', $errors));
            } else {
                $written[] = $entry;
            }
        }
        if (\count($written) > self::MAX_WRITTEN) {
            return new SageFecRefusal(\sprintf(
                'Ce fichier ajouterait %d écritures au dossier de départ, plus de %d : le dossier Sage ne partait sans doute pas du dossier de la mission.',
                \count($written),
                self::MAX_WRITTEN,
            ));
        }
        ksort($setAside);

        [$accounts, $thirdParties, $journals] = self::creations($correspondences, $written);

        return new self($correspondences, $accounts, $thirdParties, $journals, $written, $split->present, $split->absent, array_values($setAside));
    }

    /**
     * What the written entries use of the codes created, with what those lean on.
     *
     * @param list<SageCorrespondence> $correspondences
     * @param list<FecImportEntry>     $written
     *
     * @return array{list<FecImportAccount>, list<FecImportThirdParty>, list<FecImportJournal>}
     */
    private static function creations(array $correspondences, array $written): array
    {
        $usedJournals = [];
        $usedAccounts = [];
        $usedThirdParties = [];
        foreach ($written as $entry) {
            $usedJournals[$entry->journal] = true;
            foreach ($entry->lines as $line) {
                $usedAccounts['#'.$line->account] = true;
                if ('' !== $line->thirdParty) {
                    $usedThirdParties[$line->thirdParty] = true;
                }
            }
        }

        $journals = [];
        $thirdParties = [];
        foreach ($correspondences as $correspondence) {
            $creation = $correspondence->creation;
            if (SageMatch::Created !== $correspondence->match) {
                continue;
            }
            if ($creation instanceof FecImportJournal && isset($usedJournals[$creation->code]) && !isset($journals[$creation->code])) {
                $journals[$creation->code] = $creation;
                if (null !== $creation->counterpart) {
                    $usedAccounts['#'.$creation->counterpart] = true;
                }
            } elseif ($creation instanceof FecImportThirdParty && isset($usedThirdParties[$creation->code]) && !isset($thirdParties[$creation->code])) {
                $thirdParties[$creation->code] = $creation;
                $usedAccounts['#'.$creation->account] = true;
            }
        }
        $accounts = [];
        foreach ($correspondences as $correspondence) {
            $creation = $correspondence->creation;
            if ($creation instanceof FecImportAccount && isset($usedAccounts['#'.$creation->number]) && !isset($accounts['#'.$creation->number])) {
                $accounts['#'.$creation->number] = $creation;
            }
        }

        return [array_values($accounts), array_values($thirdParties), array_values($journals)];
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function cut(string $text, int $length): string
    {
        return mb_substr(self::oneLine($text), 0, $length);
    }
}
