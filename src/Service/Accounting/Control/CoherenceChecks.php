<?php

declare(strict_types=1);

namespace App\Service\Accounting\Control;

use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The coherence controls of a dossier (lot 5, step 5.7, P7): pure functions over what CoherenceReader
 * reads, one per ControlKey, each returning the anomalies it found in a sentence a student reads.
 * Nothing here corrects anything: a control points, the student decides.
 */
final class CoherenceChecks
{
    /** How many missing numbers a sentence names before it only counts the rest. */
    private const int NAMED = 10;

    /**
     * The normal side of an account by the start of its number, the most precise first: D (debit),
     * C (credit), or null for an account that may be either (a result, a variation of stock).
     */
    private const array SIDES = [
        ['108', null], ['109', 'D'], ['110', 'C'], ['119', 'D'], ['12', null], ['169', 'D'],
        ['10', 'C'], ['13', 'C'], ['14', 'C'], ['15', 'C'], ['16', 'C'],
        ['28', 'C'], ['29', 'C'], ['2', 'D'],
        ['39', 'C'], ['3', 'D'],
        ['409', 'D'], ['401', 'C'], ['403', 'C'], ['404', 'C'], ['408', 'C'],
        ['419', 'C'], ['411', 'D'], ['413', 'D'], ['416', 'D'], ['418', 'D'],
        ['421', 'C'], ['431', 'C'], ['437', 'C'], ['4456', 'D'], ['4457', 'C'], ['49', 'C'],
        ['59', 'C'], ['51', 'D'], ['53', 'D'],
        ['603', null], ['713', null], ['6', 'D'], ['7', 'C'],
    ];

    /** Words a company's name carries that tell nothing of who it is. */
    private const array LEGAL_WORDS = ['sarl', 'sas', 'sasu', 'sa', 'eurl', 'sci', 'snc', 'scop', 'ets', 'etablissements', 'ste', 'societe', 'cie'];

    /** @param list<array{number: string, label: string, balance: Money}> $accounts balances at the dossier's date */
    public static function balances(array $accounts): ControlResult
    {
        $anomalies = [];
        foreach ($accounts as $account) {
            $side = self::normalSide($account['number']);
            $balance = $account['balance'];
            if (null === $side || $balance->isZero() || ('D' === $side) === $balance->isPositive()) {
                continue;
            }
            $text = \sprintf('%s %s : solde %s %s, son sens normal est %s', $account['number'], $account['label'], 'D' === $side ? 'créditeur' : 'débiteur', FrenchFormat::amount($balance->abs()), 'D' === $side ? 'débiteur' : 'créditeur');
            if (str_starts_with($account['number'], '51')) {
                $text .= ' (un découvert : à porter en concours bancaires, 519, s’il dure)';
            }
            $anomalies[] = new Anomaly($text.'.', Anomaly::ACCOUNT, $account['number']);
        }

        return new ControlResult(ControlKey::Balances, $anomalies);
    }

    /** @param list<array{code: string, name: string, kind: ThirdPartyKind, balance: Money}> $thirdParties */
    public static function thirdPartyBalances(array $thirdParties): ControlResult
    {
        $anomalies = [];
        foreach ($thirdParties as $one) {
            $balance = $one['balance'];
            if (ThirdPartyKind::Customer === $one['kind'] && $balance->isNegative()) {
                $anomalies[] = new Anomaly(\sprintf('Client %s %s : créditeur de %s (l’entreprise lui doit de l’argent).', $one['code'], $one['name'], FrenchFormat::amount($balance->abs())), Anomaly::THIRD_PARTY, $one['code']);
            } elseif (ThirdPartyKind::Supplier === $one['kind'] && $balance->isPositive()) {
                $anomalies[] = new Anomaly(\sprintf('Fournisseur %s %s : débiteur de %s (il doit de l’argent à l’entreprise).', $one['code'], $one['name'], FrenchFormat::amount($balance)), Anomaly::THIRD_PARTY, $one['code']);
            }
        }

        return new ControlResult(ControlKey::ThirdPartyBalances, $anomalies);
    }

    /** @param list<array{journal: string, exercise: string, number: int}> $numbers the numbers of the validated entries */
    public static function numbering(array $numbers): ControlResult
    {
        $groups = [];
        foreach ($numbers as $one) {
            $groups[$one['journal'].'-'.$one['exercise']][] = $one['number'];
        }
        ksort($groups);
        $anomalies = [];
        foreach ($groups as $sequence => $taken) {
            $missing = array_values(array_diff(range(1, max($taken)), $taken));
            if ([] !== $missing) {
                $anomalies[] = new Anomaly(\sprintf('%s : %s.', $sequence, self::missing('numéro', $missing)));
            }
            $doubled = array_keys(array_filter(array_count_values($taken), static fn (int $count): bool => $count > 1));
            if ([] !== $doubled) {
                $anomalies[] = new Anomaly(\sprintf('%s : numéro %s attribué deux fois.', $sequence, implode(', ', $doubled)));
            }
        }

        return new ControlResult(ControlKey::Numbering, $anomalies);
    }

    /**
     * The pièces of the purchase and sale journals: a document entered twice in a journal (for a
     * purchase, twice for the same supplier: two suppliers may number alike), and the gaps in the
     * numbering of the invoices issued (sales journals: « FV-2026-0012 » is the prefix « FV-2026- »
     * and the number 12). A reversal and the entry it reverses are left out, as is an empty pièce.
     *
     * @param list<array{id: int, journal: string, sales: bool, document: string, thirdParty: ?string, reversal: bool, reversed: bool}> $entries
     */
    public static function documents(array $entries): ControlResult
    {
        $anomalies = [];
        $seen = [];
        $sequences = [];
        foreach ($entries as $entry) {
            $document = trim($entry['document']);
            if ('' === $document || $entry['reversal'] || $entry['reversed']) {
                continue;
            }
            $key = $entry['journal'].'|'.mb_strtoupper($document).($entry['sales'] ? '' : '|'.($entry['thirdParty'] ?? ''));
            if (isset($seen[$key])) {
                $anomalies[] = new Anomaly(\sprintf('%s · pièce %s enregistrée deux fois%s.', $entry['journal'], $document, $entry['sales'] || null === $entry['thirdParty'] ? '' : ' pour le tiers '.$entry['thirdParty']), Anomaly::ENTRY, (string) $entry['id']);
            }
            $seen[$key] = true;
            if ($entry['sales'] && 1 === preg_match('/^(.*?)(\d+)$/', $document, $match)) {
                $sequences[$entry['journal'].' · '.$match[1]][] = (int) $match[2];
            }
        }
        ksort($sequences);
        foreach ($sequences as $sequence => $taken) {
            $missing = array_values(array_diff(range(min($taken), max($taken)), $taken));
            if ([] !== $missing) {
                $anomalies[] = new Anomaly(\sprintf('%s… : %s dans la suite des factures émises.', $sequence, self::missing('numéro', $missing)));
            }
        }

        return new ControlResult(ControlKey::Documents, $anomalies);
    }

    /**
     * The VAT of each entry of the purchase and sale journals against its base: the base is what its
     * lines of classes 2 (but 28 and 29), 6 and 7 add up to, the VAT what its 4456 and 4457 lines do,
     * both taken whole. One rate of the millésime must give the VAT from the base, to the cent per
     * base line (each line rounded); an entry with several VAT lines or several base lines may mix
     * rates: its VAT then lies between the base at the lowest rate and at the highest. An entry
     * without VAT is not checked (an exempt invoice); VAT without a base is an anomaly. An advance (4191,
     * 4091) is a base too when it is booked without its VAT - a deposit invoice, the invoice that takes it
     * back (step 12.2) -, and none when it is booked with it: either reading may give a rate.
     *
     * @param list<array{id: int, label: string, lines: list<array{0: string, 1: Money}>}> $entries lines as number, debit minus credit
     * @param list<BigDecimal>                                                              $rates   percent
     */
    public static function vat(array $entries, array $rates): ControlResult
    {
        if ([] === $rates) {
            return new ControlResult(ControlKey::Vat, [new Anomaly('Aucun taux de TVA en vigueur à la date du dossier : le contrôle ne peut pas se faire.')]);
        }
        $anomalies = [];
        foreach ($entries as $entry) {
            $base = Money::zero();
            $vat = Money::zero();
            $baseLines = 0;
            $vatLines = 0;
            $advances = Money::zero();
            foreach ($entry['lines'] as [$number, $amount]) {
                if (str_starts_with($number, '4456') || str_starts_with($number, '4457')) {
                    $vat = $vat->plus($amount);
                    ++$vatLines;
                } elseif (('2' === $number[0] && !str_starts_with($number, '28') && !str_starts_with($number, '29')) || '6' === $number[0] || '7' === $number[0]) {
                    $base = $base->plus($amount);
                    ++$baseLines;
                } elseif (str_starts_with($number, '4191') || str_starts_with($number, '4091')) {
                    $advances = $advances->plus($amount);
                }
            }
            $vat = $vat->abs();
            if ($vat->isZero()) {
                continue;
            }
            $withAdvances = $base->plus($advances)->abs();
            if (!$advances->isZero() && !$withAdvances->isZero() && self::fits($withAdvances, $vat, $rates, $baseLines + 1, $vatLines > 1 || $baseLines > 1)) {
                continue;
            }
            $base = $base->isZero() ? $withAdvances : $base->abs();
            if ($base->isZero()) {
                $anomalies[] = new Anomaly(\sprintf('%s : TVA de %s sans base hors taxes (aucune ligne de charge, de produit ni d’immobilisation).', $entry['label'], FrenchFormat::amount($vat)), Anomaly::ENTRY, (string) $entry['id']);
                continue;
            }
            if (self::fits($base, $vat, $rates, max(1, $baseLines), $vatLines > 1 || $baseLines > 1)) {
                continue;
            }
            $implied = BigRational::of($vat->cents)->dividedBy($base->cents)->multipliedBy(100)->toScale(1, RoundingMode::HalfUp);
            $anomalies[] = new Anomaly(\sprintf(
                '%s : TVA de %s pour une base hors taxes de %s, soit %s ; aucun taux en vigueur (%s) ne la donne.',
                $entry['label'],
                FrenchFormat::amount($vat),
                FrenchFormat::amount($base),
                FrenchFormat::percent($implied),
                implode(', ', array_map(static fn (BigDecimal $rate): string => FrenchFormat::percent($rate), $rates)),
            ), Anomaly::ENTRY, (string) $entry['id']);
        }

        return new ControlResult(ControlKey::Vat, $anomalies);
    }

    /**
     * Third parties of one kind under the same SIREN, or the same name once accents, case,
     * punctuation and legal forms are set aside (« Girard SARL », « GIRARD »).
     *
     * @param list<array{code: string, name: string, kind: ThirdPartyKind, siren: ?string}> $thirdParties
     */
    public static function duplicates(array $thirdParties): ControlResult
    {
        $groups = [];
        foreach ($thirdParties as $one) {
            $name = self::normalName($one['name']);
            if ('' !== $name) {
                $groups[$one['kind']->value.'|nom|'.$name][] = $one;
            }
            $siren = preg_replace('/\D/', '', (string) $one['siren']);
            if (9 === \strlen((string) $siren)) {
                $groups[$one['kind']->value.'|siren|'.$siren][] = $one;
            }
        }
        $anomalies = [];
        $named = [];
        foreach ($groups as $key => $members) {
            if (\count($members) < 2) {
                continue;
            }
            $codes = array_map(static fn (array $one): string => $one['code'], $members);
            $pair = implode(',', $codes);
            if (isset($named[$pair])) {
                continue;
            }
            $named[$pair] = true;
            $anomalies[] = new Anomaly(\sprintf(
                '%s : %s.',
                implode(' et ', array_map(static fn (array $one): string => $one['code'].' '.$one['name'], $members)),
                str_contains($key, '|siren|') ? 'même SIREN '.$members[0]['siren'] : 'même nom',
            ), Anomaly::THIRD_PARTY, $members[1]['code']);
        }

        return new ControlResult(ControlKey::Duplicates, $anomalies);
    }

    /** The normal side of an account, null when it may be either. */
    public static function normalSide(string $number): ?string
    {
        foreach (self::SIDES as [$prefix, $side]) {
            if (str_starts_with($number, $prefix)) {
                // In classes 6 and 7, a third digit 9 is the reduction of its account (609, 709): the other side.
                if (null !== $side && \in_array($number[0], ['6', '7'], true) && '9' === ($number[2] ?? '')) {
                    return 'D' === $side ? 'C' : 'D';
                }

                return $side;
            }
        }

        return null;
    }

    /** @param list<BigDecimal> $rates */
    private static function fits(Money $base, Money $vat, array $rates, int $tolerance, bool $mixed): bool
    {
        $amounts = [];
        foreach ($rates as $rate) {
            $amount = $base->times($rate->dividedBy(100, 10), RoundingMode::HalfUp);
            if (abs($amount->cents - $vat->cents) <= $tolerance) {
                return true;
            }
            $amounts[] = $amount->cents;
        }

        return $mixed && $vat->cents >= min($amounts) - $tolerance && $vat->cents <= max($amounts) + $tolerance;
    }

    /** @param list<int> $missing */
    private static function missing(string $what, array $missing): string
    {
        $named = \array_slice($missing, 0, self::NAMED);
        $rest = \count($missing) - \count($named);
        $list = 1 === \count($named) ? $named[0] : implode(', ', \array_slice($named, 0, -1)).' et '.$named[\count($named) - 1];

        return \sprintf('%s %s absent%s', 1 === \count($missing) ? $what : $what.'s', $list, \count($missing) > 1 ? 's' : '').($rest > 0 ? \sprintf(' (et %d autres)', $rest) : '');
    }

    private static function normalName(string $name): string
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT', $name);
        $words = preg_split('/[^a-z0-9]+/', strtolower($ascii), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_values(array_diff($words, self::LEGAL_WORDS)));
    }
}
