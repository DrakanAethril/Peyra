<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Accounting\AccountNature;
use App\Enum\Accounting\JournalType;
use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Chart\AccountSearch;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportJournal;
use App\Service\Accounting\Fec\Import\FecImportReading;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;
use App\Service\ThirdParty\AuxiliaryCode;
use App\Service\ThirdParty\ThirdPartyCode;

/**
 * What each code of a Sage export stands for in the student's copy (lot 8, conception § 15) - a
 * pure function over the file read, the copy's DossierPlan and the teacher's decisions for the
 * mission, which come first when the dossier holds their target. Then the rule, in its order:
 *
 * - **account** (CompteNum): the same number, padded to six digits when shorter; else the only
 *   account of the dossier with the same root once the trailing zeros are dropped (`60140000` and
 *   `601400` have the root `6014`) - when several have it, the root padded to six digits if the
 *   dossier holds it; else created in the deposit, the root padded to six digits, the file's label,
 *   collective when its lines name third parties. A number Peyra cannot hold (letters, more than
 *   eight digits once the zeros are dropped, class 0 or 9) has no correspondence;
 * - **third party** (CompAuxNum): the third party whose auxiliary code it is; else whose code it
 *   is; else the only one of the same name (case and accents aside) kept on the same collective;
 *   else created in the deposit - its kind read from the collective as the FEC import does, the
 *   CompAuxNum as its auxiliary code when it is one Peyra writes and nobody holds it (else one is
 *   proposed), its kind's next code - when ThirdPartyRules accepts it, its sentences the reason
 *   otherwise. One whose account has no correspondence has none;
 * - **journal** (JournalCode): the same code; else the only journal of the same type (purchases,
 *   sales, à-nouveaux), or the bank (cash) journal whose counterpart is the bank (cash) account on
 *   every entry - the type read as the FEC import reads it (FecImportReading::journalType()) on the
 *   accounts after correspondence; else created in the deposit with that type, unless its code is
 *   not one Peyra writes (1 to 6 capitals or digits).
 */
final class SageCorrespondenceRules
{
    /** More digits than this once the trailing zeros are dropped, and the account cannot be held. */
    private const int MAX_ROOT = 8;

    /** The key a code of Sage is known by: spaces removed, a third party's and a journal's upper-cased. */
    public static function key(SageCodeKind $kind, string $raw): string
    {
        return match ($kind) {
            SageCodeKind::Account => AccountNumber::normalize($raw),
            SageCodeKind::ThirdParty => AuxiliaryCode::normalize($raw),
            SageCodeKind::Journal => mb_strtoupper(AccountNumber::normalize($raw)),
        };
    }

    /**
     * @param list<SageDecision> $decisions
     *
     * @return list<SageCorrespondence> the accounts, then the third parties, then the journals, each in the file's order
     */
    public static function propose(SageFecFile $file, DossierPlan $plan, array $decisions): array
    {
        $decided = [];
        foreach ($decisions as $decision) {
            $decided[$decision->kind->value]['#'.$decision->code] = $decision->target;
        }

        /** @var array<string, array{label: string, auxiliary: bool}> $accounts by « #key » */
        $accounts = [];
        /** @var array<string, array{label: string, accounts: list<string>, line: int}> $thirdParties by « #key » */
        $thirdParties = [];
        /** @var array<string, array{label: string, entries: list<SageFecEntry>, line: int}> $journals by « #key » */
        $journals = [];
        foreach ($file->entries as $entry) {
            $journal = self::key(SageCodeKind::Journal, $entry->journal);
            $journals['#'.$journal] ??= ['label' => $entry->journalLabel, 'entries' => [], 'line' => $entry->line];
            $journals['#'.$journal]['entries'][] = $entry;
            foreach ($entry->lines as $line) {
                $account = self::key(SageCodeKind::Account, $line->account);
                $auxiliary = self::key(SageCodeKind::ThirdParty, $line->auxiliary);
                $accounts['#'.$account] ??= ['label' => $line->accountLabel, 'auxiliary' => false];
                if ('' !== $auxiliary) {
                    $accounts['#'.$account]['auxiliary'] = true;
                    $thirdParties['#'.$auxiliary] ??= ['label' => $line->auxiliaryLabel, 'accounts' => [], 'line' => $line->line];
                    $thirdParties['#'.$auxiliary]['accounts'][] = $account;
                }
            }
        }

        $correspondences = [];
        $mapped = [];
        $created = [];
        foreach ($accounts as $key => $read) {
            $code = substr($key, 1);
            $correspondence = self::account($code, $read['label'], $read['auxiliary'], $plan, $decided[SageCodeKind::Account->value]['#'.$code] ?? null, $created);
            if ($correspondence->creation instanceof FecImportAccount) {
                $created['#'.$correspondence->creation->number] = $correspondence->creation;
            }
            $mapped['#'.$code] = $correspondence->target;
            $correspondences[] = $correspondence;
        }

        $rehearsal = new SageRehearsal($plan);
        foreach ($created as $account) {
            $rehearsal->addAccount($account);
        }
        $codes = array_map(static fn (DossierPlanThirdParty $thirdParty): string => $thirdParty->code, $plan->thirdParties);
        $auxiliaries = [];
        foreach ($plan->thirdParties as $thirdParty) {
            if (null !== $thirdParty->auxiliaryCode) {
                $auxiliaries[$thirdParty->auxiliaryCode] = true;
            }
        }
        foreach ($thirdParties as $key => $read) {
            $code = substr($key, 1);
            $collective = null;
            foreach ($read['accounts'] as $account) {
                $collective ??= $mapped['#'.$account] ?? null;
            }
            $correspondence = self::thirdParty($code, $read['label'], $read['line'], $collective, $plan, $decided[SageCodeKind::ThirdParty->value]['#'.$code] ?? null, $codes, $auxiliaries, $rehearsal);
            if ($correspondence->creation instanceof FecImportThirdParty) {
                $codes[] = $correspondence->creation->code;
                $auxiliaries[$correspondence->creation->auxiliaryCode] = true;
            }
            $correspondences[] = $correspondence;
        }

        $starts = $plan->exerciseStarts();
        $openingTaken = false;
        foreach ($journals as $key => $read) {
            $code = substr($key, 1);
            $entryAccounts = [];
            $atStart = true;
            foreach ($read['entries'] as $entry) {
                $atStart = $atStart && \in_array($entry->date->format('Y-m-d'), $starts, true);
                $own = [];
                foreach ($entry->lines as $line) {
                    $account = $mapped['#'.self::key(SageCodeKind::Account, $line->account)] ?? null;
                    if (null !== $account) {
                        $own[] = $account;
                    }
                }
                $entryAccounts[] = $own;
            }
            [$type, $counterpart] = FecImportReading::journalType($code, $read['label'], $entryAccounts, $atStart, $openingTaken);
            $openingTaken = $openingTaken || JournalType::Opening === $type;
            $correspondences[] = self::journal($code, $read['label'], $read['line'], $type, $counterpart, $plan, $decided[SageCodeKind::Journal->value]['#'.$code] ?? null);
        }

        return $correspondences;
    }

    /**
     * @param array<string, FecImportAccount> $created the accounts already created for the file, by « #number »
     */
    private static function account(string $code, string $label, bool $auxiliary, DossierPlan $plan, ?string $decided, array $created): SageCorrespondence
    {
        $label = self::cut($label, 200);
        if (null !== $decided && null !== $plan->account($decided)) {
            return new SageCorrespondence(SageCodeKind::Account, $code, $label, SageMatch::Decided, $decided);
        }
        if (1 !== preg_match('/^\d+$/', $code)) {
            return self::none(SageCodeKind::Account, $code, $label, 'un numéro de compte ne s’écrit qu’avec des chiffres.');
        }
        $root = rtrim($code, '0');
        if ('' === $root || '0' === $code[0] || '9' === $code[0]) {
            return self::none(SageCodeKind::Account, $code, $label, 'un compte du dossier commence par sa classe, de 1 à 8.');
        }
        if (\strlen($root) > self::MAX_ROOT) {
            return self::none(SageCodeKind::Account, $code, $label, \sprintf('un compte du dossier compte au plus %d chiffres.', self::MAX_ROOT));
        }

        $same = \strlen($code) < AccountNumber::COPIED_LENGTH ? str_pad($code, AccountNumber::COPIED_LENGTH, '0') : $code;
        if (null !== $plan->account($same)) {
            return new SageCorrespondence(SageCodeKind::Account, $code, $label, SageMatch::SameCode, $same);
        }
        $rooted = array_values(array_filter($plan->accounts, static fn (DossierPlanAccount $account): bool => rtrim($account->number, '0') === $root));
        $derived = \strlen($root) < AccountNumber::COPIED_LENGTH ? str_pad($root, AccountNumber::COPIED_LENGTH, '0') : $root;
        if (1 === \count($rooted)) {
            return new SageCorrespondence(SageCodeKind::Account, $code, $label, SageMatch::SameRoot, $rooted[0]->number);
        }
        if ([] !== $rooted && null !== $plan->account($derived)) {
            return new SageCorrespondence(SageCodeKind::Account, $code, $label, SageMatch::SameRoot, $derived);
        }

        $creation = $created['#'.$derived] ?? new FecImportAccount(
            $derived,
            '' === $label ? 'Compte '.$code : $label,
            $auxiliary && AccountNumber::mayBeCollective($derived),
            AccountNumber::isLettrableByDefault($derived),
        );

        return new SageCorrespondence(SageCodeKind::Account, $code, $label, SageMatch::Created, $derived, $creation);
    }

    /**
     * @param list<string>        $codes       every third party's code already taken
     * @param array<string, true> $auxiliaries every auxiliary code already taken
     */
    private static function thirdParty(string $code, string $label, int $line, ?string $collective, DossierPlan $plan, ?string $decided, array $codes, array $auxiliaries, SageRehearsal $rehearsal): SageCorrespondence
    {
        $label = self::cut($label, 120);
        if (null !== $decided && null !== $plan->thirdParty($decided)) {
            return new SageCorrespondence(SageCodeKind::ThirdParty, $code, $label, SageMatch::Decided, $decided);
        }
        foreach ($plan->thirdParties as $thirdParty) {
            if ($thirdParty->auxiliaryCode === $code) {
                return new SageCorrespondence(SageCodeKind::ThirdParty, $code, $label, SageMatch::SameAuxiliary, $thirdParty->code);
            }
        }
        if (null !== $plan->thirdParty($code)) {
            return new SageCorrespondence(SageCodeKind::ThirdParty, $code, $label, SageMatch::SameCode, $code);
        }
        $name = AccountSearch::fold($label);
        if ('' !== $name && null !== $collective) {
            $named = array_values(array_filter(
                $plan->thirdParties,
                static fn (DossierPlanThirdParty $thirdParty): bool => $thirdParty->account === $collective && AccountSearch::fold($thirdParty->name) === $name,
            ));
            if (1 === \count($named)) {
                return new SageCorrespondence(SageCodeKind::ThirdParty, $code, $label, SageMatch::SameName, $named[0]->code);
            }
        }
        if (null === $collective) {
            return self::none(SageCodeKind::ThirdParty, $code, $label, 'son compte n’a pas de correspondance dans le dossier.');
        }

        $kind = match (AccountNature::of($collective)) {
            AccountNature::Supplier => ThirdPartyKind::Supplier,
            AccountNature::Customer => ThirdPartyKind::Customer,
            AccountNature::Employee => ThirdPartyKind::Employee,
            default => ThirdPartyKind::Other,
        };
        $name = '' === $label ? $code : $label;
        $auxiliary = null === AuxiliaryCode::fault($code) && !isset($auxiliaries[$code])
            ? $code
            : AuxiliaryCode::suggest($collective, $name, static fn (string $candidate): bool => isset($auxiliaries[$candidate]));
        $creation = new FecImportThirdParty(ThirdPartyCode::next($kind, $codes), $auxiliary, $name, $kind, $collective, $line);
        $errors = $rehearsal->addThirdParty($creation);
        if ([] !== $errors) {
            return self::none(SageCodeKind::ThirdParty, $code, $label, mb_lcfirst(implode(' ', $errors)));
        }

        return new SageCorrespondence(SageCodeKind::ThirdParty, $code, $label, SageMatch::Created, $creation->code, $creation);
    }

    private static function journal(string $code, string $label, int $line, JournalType $type, ?string $counterpart, DossierPlan $plan, ?string $decided): SageCorrespondence
    {
        $label = self::cut($label, 80);
        if (null !== $decided && null !== $plan->journal($decided)) {
            return new SageCorrespondence(SageCodeKind::Journal, $code, $label, SageMatch::Decided, $decided);
        }
        if (null !== $plan->journal($code)) {
            return new SageCorrespondence(SageCodeKind::Journal, $code, $label, SageMatch::SameCode, $code);
        }
        if (\in_array($type, [JournalType::Purchases, JournalType::Sales, JournalType::Opening], true)) {
            $typed = array_values(array_filter($plan->journals, static fn (DossierPlanJournal $journal): bool => $journal->type === $type));
            if (1 === \count($typed)) {
                return new SageCorrespondence(SageCodeKind::Journal, $code, $label, SageMatch::SameType, $typed[0]->code);
            }
        }
        if (null !== $counterpart) {
            foreach ($plan->journals as $journal) {
                if ($journal->type === $type && $journal->counterpart === $counterpart) {
                    return new SageCorrespondence(SageCodeKind::Journal, $code, $label, SageMatch::SameCounterpart, $journal->code);
                }
            }
        }
        if (1 !== preg_match('/^[A-Z0-9]{1,6}$/', $code)) {
            return self::none(SageCodeKind::Journal, $code, $label, 'un code de journal compte de 1 à 6 lettres ou chiffres, sans accent.');
        }

        return new SageCorrespondence(SageCodeKind::Journal, $code, $label, SageMatch::Created, $code, new FecImportJournal($code, '' === $label ? $code : $label, $type, $counterpart, $line));
    }

    private static function none(SageCodeKind $kind, string $code, string $label, string $reason): SageCorrespondence
    {
        return new SageCorrespondence($kind, $code, $label, SageMatch::None, null, null, $reason);
    }

    private static function cut(string $text, int $length): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $length);
    }
}
