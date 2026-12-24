<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Reads the « codes de TVA » in the entries (step 3.1a). An entry carries no VAT code: the nature of
 * an operation is read from the VAT account it uses (4457 collected, 4452 due by the buyer, 44562 on
 * fixed assets, 4456 on the rest, 4458 not due yet) and from its third party's country (another
 * member state, or outside the Union); its rate from the tax over the base of the entry's charge,
 * product or fixed asset lines, matched against the millésime's rates. Pure.
 *
 * - A liquidation entry (a line on 4455 or 44567) is no operation: left out.
 * - VAT on receipts (445800) becomes due when a payment moves it to 445710: its base is the tax over
 *   the rate of the invoices settled; when the receipt was typed as a plain entry, no invoice says it and the
 *   rate is the one what the customer paid reads at (step 9B.5). A provision received (4191, no product) reads
 *   its rate on the advance itself.
 * - A sale (accounts 70) with no VAT is, by its customer's country and what it sells (SaleNature): for
 *   goods an intra-community supply or an export; for services to a business established outside France
 *   an operation not taxable there (art. 259-1 of the CGI, line E2); else it is set apart; collected VAT whose base or rate does not read is set apart too, and
 *   declared once the entry is corrected. Deductible VAT is always counted, its rate shown when it reads.
 * - A sale whose VAT waits on 445800 declares nothing before it is paid (services on receipts); goods, taxed on
 *   delivery, and any sale of a company on debits are set apart, as is a receipt that left that VAT waiting.
 * - A cut-off entry of the closing (revenue against 487, 418 or 4198) bills nobody: it declares nothing.
 * - Several VAT lines in one entry are matched to their bases by trying each split of its base lines. When two rates share a line - an
 *   account credited once for sales at both (step 9E.R1a) -, no split reads: the bases are then those the taxes themselves give, if one
 *   choice of rates alone, a different one for each tax, adds up to the whole.
 */
final class VatEntryReading
{
    /** Charge and fixed asset accounts of goods: an autoliquidated purchase of these is an acquisition of goods, else a service. */
    public const array GOODS = ['601', '602', '605', '606', '607', '21', '23'];

    /** The most base lines an entry with several VAT lines is split over (beyond, the entry is set apart). */
    private const int MAX_SPLIT_LINES = 10;

    /**
     * @param list<VatEntryFact>      $entries
     * @param array<string, BigDecimal> $rates     rate key => fraction (0.2 for 20 %)
     * @param list<string>            $euCountries
     */
    public static function read(array $entries, array $rates, array $euCountries, string $homeCountry = 'FR', bool $servicesOnDebits = false): VatReading
    {
        $items = [];
        $apart = [];
        $drafts = [];
        foreach ($entries as $entry) {
            if (!$entry->validated) {
                $drafts[] = $entry;
                continue;
            }
            if (self::isLiquidation($entry)) {
                continue;
            }
            [$entryItems, $entryApart] = self::readEntry($entry, $rates, $euCountries, $homeCountry, $servicesOnDebits);
            array_push($items, ...$entryItems);
            array_push($apart, ...$entryApart);
        }

        return new VatReading($items, $apart, $drafts);
    }

    /**
     * The rates of the VAT an invoice left on receipts (445800), read as collected VAT would be: what a
     * payment that settles it makes due is at these rates.
     *
     * @param array<string, BigDecimal> $rates
     *
     * @return list<string>
     */
    public static function receiptRates(VatEntryFact $invoice, array $rates): array
    {
        $lines = array_map(static fn (VatLineFact $line): VatLineFact => str_starts_with($line->account, '4458') ? new VatLineFact('4457', $line->debit, $line->credit, $line->country) : $line, $invoice->lines);
        [$items] = self::readEntry(new VatEntryFact($invoice->entryId, $invoice->journal, $invoice->date, $invoice->document, $invoice->label, $lines), $rates, [], '');

        return array_values(array_unique(array_filter(array_map(static fn (VatItem $item): ?string => $item->rate, $items), static fn (?string $rate): bool => null !== $rate)));
    }

    /** A liquidation entry (a line on 4455 or 44567) declares nothing: the reading and the cadrage leave it out. */
    public static function isLiquidation(VatEntryFact $entry): bool
    {
        foreach ($entry->lines as $line) {
            if (str_starts_with($line->account, '4455') || str_starts_with($line->account, '44567')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A payment that makes VAT on receipts due (445800 → 445710), or a rejected one that puts it back; a product
     * passed with it (a difference on 758000) changes nothing when the VAT is moved whole.
     */
    public static function isReceipt(VatEntryFact $entry): bool
    {
        return $entry->touches('4457') && $entry->touches('4458')
            && (!$entry->touches('7') || (!$entry->touches('70') && 0 === $entry->credited('4457') + $entry->credited('4458')));
    }

    /** A cut-off entry of the closing, or its reversal: revenue against 487, 418 or 4198, no customer billed, no VAT due. */
    public static function isCutOff(VatEntryFact $entry): bool
    {
        return $entry->touches('70')
            && ($entry->touches('487') || $entry->touches('418') || $entry->touches('4198'))
            && !$entry->touches('4457') && !$entry->touches('411') && !$entry->touches('413') && !$entry->touches('416');
    }

    /**
     * @param array<string, BigDecimal> $rates
     * @param list<string>              $euCountries
     *
     * @return array{list<VatItem>, list<VatApart>}
     */
    private static function readEntry(VatEntryFact $entry, array $rates, array $euCountries, string $homeCountry, bool $servicesOnDebits = false): array
    {
        $collected = self::linesOn($entry, static fn (string $a): bool => str_starts_with($a, '4457'));
        $reverse = self::linesOn($entry, static fn (string $a): bool => str_starts_with($a, '4452'));
        $deductible = self::linesOn($entry, static fn (string $a): bool => str_starts_with($a, '4456') && !str_starts_with($a, '44567'));
        $pending = self::linesOn($entry, static fn (string $a): bool => str_starts_with($a, '4458'));
        $country = self::country($entry);
        $items = [];
        $apart = [];

        if ([] !== $reverse) {
            $base = self::baseLines($entry, ['2', '6'], false);
            $tax = self::sum($reverse);
            $operation = self::reverseOperation($country, $base, $euCountries, $homeCountry);
            $rate = self::rateOf(self::total($base), $tax, \count($base), $rates);
            if (null === $rate) {
                $apart[] = self::apart($entry, 'TVA autoliquidée dont le taux ne se lit pas sur la base', $tax);
            } else {
                $items[] = self::item($entry, $operation, $rate, self::total($base), $tax, $base, $reverse);
            }
            foreach ($deductible as $line) {
                $deduction = VatOperation::Import === $operation ? VatOperation::DeductibleImport : (str_starts_with($line->account, '44562') ? VatOperation::DeductibleAssets : VatOperation::DeductibleOther);
                $items[] = self::item($entry, $deduction, $rate, self::total($base), $line->debit - $line->credit, $base, [$line]);
            }

            return [$items, $apart];
        }

        if ([] !== $collected) {
            if (self::isReceipt($entry)) {
                // VAT on receipts made due by a payment: 445800 → 445710.
                $tax = self::sum($collected);
                $known = array_values(array_unique($entry->transferRates));
                $rate = [] === $known ? self::receiptRate($entry, $tax, $rates) : (1 === \count($known) ? $known[0] : null);
                if (null !== $rate && isset($rates[$rate])) {
                    $base = BigDecimal::of($tax)->dividedBy($rates[$rate], 0, RoundingMode::HalfUp)->toInt();
                    $items[] = self::item($entry, VatOperation::DomesticSale, $rate, $base, $tax, [], $collected);
                } else {
                    $apart[] = self::apart($entry, 'TVA sur les encaissements dont la facture réglée ne dit pas le taux', $tax);
                }
                if (0 !== $entry->leftWaitingTax) {
                    $apart[] = self::apart($entry, 'Encaissement dont la TVA virée au 445710 n’est pas celle de la facture réglée', $entry->leftWaitingTax);
                }
            } else {
                $saleBase = self::baseLines($entry, [] === $deductible ? ['6', '7'] : ['7'], true);
                $advances = array_map(static fn (VatLineFact $line): VatLineFact => new VatLineFact($line->account, $line->credit, $line->debit, $line->country), self::linesOn($entry, static fn (string $a): bool => str_starts_with($a, '4191')));
                if ([] === $saleBase || ([] !== $pending && [] !== $advances)) {
                    // A provision received from a customer: its VAT is due at once, on the advance - and taken back
                    // on it by the final invoice, whose own VAT waits for its payment.
                    $saleBase = $advances;
                } elseif ([] !== $advances) {
                    // The final invoice takes the advance back, base and VAT.
                    array_push($saleBase, ...$advances);
                }
                [$found, $missing] = self::split($entry, VatOperation::DomesticSale, $collected, $saleBase, true, $rates);
                if (null !== $missing && [] !== ($products = self::baseLines($entry, ['7'], true)) && \count($products) < \count($saleBase)) {
                    // A sale of a fixed asset carries its charges beside its price (the dotation's complement, the book
                    // value out on 657): the rate reads on the products alone (review 3.9).
                    [$found, $missing] = self::split($entry, VatOperation::DomesticSale, $collected, $products, true, $rates);
                }
                array_push($items, ...$found);
                if (null !== $missing) {
                    $apart[] = self::apart($entry, $missing, self::sum($collected));
                }
            }
        } elseif (0 !== $entry->leftWaitingTax) {
            $apart[] = self::apart($entry, 'Encaissement dont la TVA est restée au 445800 : elle est due et n’est pas virée au 445710', $entry->leftWaitingTax);
        } elseif (!$entry->touches('70') || self::isCutOff($entry)) {
            // Nothing sold, or a cut-off entry of the closing: nothing to declare.
        } elseif ([] !== $pending) {
            $waiting = self::sum($pending);
            if ($servicesOnDebits) {
                $apart[] = self::apart($entry, 'TVA en attente au 445800 alors que la société la paie sur les débits', $waiting);
            } elseif (SaleNature::hasGoods(array_map(static fn (VatLineFact $line): string => $line->account, $entry->lines))) {
                $apart[] = self::apart($entry, 'Vente de biens dont la TVA attend au 445800 : elle est due dès la livraison', $waiting);
            }
        } else {
            $base = self::baseLines($entry, ['6', '7'], true);
            if (null !== $country && $country !== $homeCountry) {
                $nature = SaleNature::services(array_map(static fn (VatLineFact $line): string => $line->account, $base));
                $goods = array_values(array_filter($base, static fn (int $i): bool => !$nature[$i], \ARRAY_FILTER_USE_KEY));
                $services = array_values(array_filter($base, static fn (int $i): bool => $nature[$i], \ARRAY_FILTER_USE_KEY));
                if ([] !== $goods) {
                    $operation = \in_array($country, $euCountries, true) ? VatOperation::IntraSupply : VatOperation::Export;
                    $items[] = self::item($entry, $operation, null, self::total($goods), 0, $goods, []);
                }
                if ([] !== $services) {
                    // Monaco is French territory for VAT; a private person abroad is taxed in France (art. 259, 2°).
                    if (SaleNature::MONACO === $country) {
                        $apart[] = self::apart($entry, 'Vente sans TVA à un client établi en France', 0);
                    } elseif (self::isIndividual($entry)) {
                        $apart[] = self::apart($entry, 'Prestation de services sans TVA à un particulier : la TVA française est due', 0);
                    } else {
                        $items[] = self::item($entry, VatOperation::ForeignServiceSupply, null, self::total($services), 0, $services, []);
                    }
                }
            } else {
                $apart[] = self::apart($entry, 'Vente sans TVA à un client établi en France', 0);
            }
        }

        if ([] !== $deductible) {
            $purchaseBase = self::baseLines($entry, [] === $collected ? ['2', '6', '7'] : ['2', '6'], false);
            foreach (self::groupDeductible($deductible) as $operation => $lines) {
                [$found] = self::split($entry, VatOperation::from($operation), $lines, $purchaseBase, false, $rates, true);
                array_push($items, ...$found);
            }
        }

        return [$items, $apart];
    }

    /**
     * The rate of a receipt typed without its invoice: the tax made due against what the customers' accounts were
     * settled for, taxes included (a rejected payment reads the same way, negative). When disbursements were
     * paid with the fees, no rate matches the whole: the only one whose base and tax fit within what was
     * paid, else none - two would fit, nobody knows.
     *
     * @param array<string, BigDecimal> $rates
     */
    private static function receiptRate(VatEntryFact $entry, int $tax, array $rates): ?string
    {
        $settled = self::linesOn($entry, static fn (string $a): bool => str_starts_with($a, '411') || str_starts_with($a, '416'));
        $paid = self::sum($settled);
        $exact = self::rateOf($paid - $tax, $tax, \count($settled), $rates);
        if (null !== $exact || ($paid < 0) !== ($tax < 0)) {
            return $exact;
        }
        $fitting = array_filter($rates, static fn (BigDecimal $rate): bool => $rate->isPositive() && BigDecimal::of(abs($tax))->dividedBy($rate, 0, RoundingMode::HalfUp)->toInt() + abs($tax) <= abs($paid));

        return 1 === \count($fitting) ? (string) array_key_first($fitting) : null;
    }

    /**
     * @param list<VatLineFact> $lines
     *
     * @return array<string, list<VatLineFact>>
     */
    private static function groupDeductible(array $lines): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $operation = str_starts_with($line->account, '44562') ? VatOperation::DeductibleAssets : VatOperation::DeductibleOther;
            $groups[$operation->value][] = $line;
        }

        return $groups;
    }

    /**
     * Matches VAT lines to base lines. One VAT line takes every base line; several try each split of
     * the base lines between them, each part's rate reading. A deduction that does not read is still
     * counted, without a rate.
     *
     * @param list<VatLineFact>         $vatLines
     * @param list<VatLineFact>         $baseLines
     * @param array<string, BigDecimal> $rates
     *
     * @return array{list<VatItem>, ?string} the items, and the reason when the collected VAT does not read
     */
    private static function split(VatEntryFact $entry, VatOperation $operation, array $vatLines, array $baseLines, bool $creditSide, array $rates, bool $countAnyway = false): array
    {
        $taxes = array_map(static fn (VatLineFact $line): int => $creditSide ? $line->credit - $line->debit : $line->debit - $line->credit, $vatLines);
        if (1 === \count($vatLines)) {
            $rate = self::rateOf(self::total($baseLines), $taxes[0], \count($baseLines), $rates);
            if (null === $rate && !$countAnyway) {
                return [[], [] === $baseLines ? 'TVA collectée sans base (aucun compte de produit dans l’écriture)' : 'TVA collectée dont le taux ne se lit pas sur la base'];
            }

            return [[self::item($entry, $operation, $rate, self::total($baseLines), $taxes[0], $baseLines, $vatLines)], null];
        }
        $assignment = \count($baseLines) <= self::MAX_SPLIT_LINES ? self::assign($baseLines, $taxes, $rates, 0, array_fill(0, \count($taxes), [])) : null;
        if (null === $assignment) {
            if ($countAnyway) {
                return [array_map(static fn (VatLineFact $line, int $tax): VatItem => self::item($entry, $operation, null, 0, $tax, [], [$line]), $vatLines, $taxes), null];
            }

            $shared = self::shared(self::total($baseLines), $taxes, $rates);
            if (null === $shared) {
                return [[], 'Plusieurs lignes de TVA que l’outil ne sait pas rattacher à leurs bases'];
            }

            return [array_map(static fn (VatLineFact $line, int $tax, array $part): VatItem => self::item($entry, $operation, $part[0], $part[1], $tax, $baseLines, [$line]), $vatLines, $taxes, $shared), null];
        }
        $items = [];
        foreach ($vatLines as $index => $line) {
            [$rate, $lines] = $assignment[$index];
            $items[] = self::item($entry, $operation, $rate, self::total($lines), $taxes[$index], $lines, [$line]);
        }

        return [$items, null];
    }

    /**
     * Each base line given to one VAT line, depth first; a complete split whose every part reads at a
     * rate is the answer.
     *
     * @param list<VatLineFact>             $baseLines
     * @param list<int>                     $taxes
     * @param array<string, BigDecimal>     $rates
     * @param list<list<VatLineFact>>       $parts
     *
     * @return list<array{string, list<VatLineFact>}>|null
     */
    private static function assign(array $baseLines, array $taxes, array $rates, int $next, array $parts): ?array
    {
        if ($next === \count($baseLines)) {
            $answer = [];
            foreach ($taxes as $index => $tax) {
                $rate = [] === $parts[$index] ? null : self::rateOf(self::total($parts[$index]), $tax, \count($parts[$index]), $rates);
                if (null === $rate) {
                    return null;
                }
                $answer[] = [$rate, $parts[$index]];
            }

            return $answer;
        }
        foreach (array_keys($taxes) as $index) {
            $tried = $parts;
            $tried[$index][] = $baseLines[$next];
            $answer = self::assign($baseLines, $taxes, $rates, $next + 1, $tried);
            if (null !== $answer) {
                return $answer;
            }
        }

        return null;
    }

    /**
     * The rate and the base of each tax when their bases are booked together: every tax at a rate of its own, its base the tax over the
     * rate, the lowest rate - whose tax says its base the least precisely - taking what is left of the whole; each must read as any
     * other would (rateOf()). Null when no choice of rates does, or two do: nobody knows which.
     *
     * @param list<int>                 $taxes
     * @param array<string, BigDecimal> $rates
     *
     * @return list<array{string, int}>|null
     */
    private static function shared(int $total, array $taxes, array $rates): ?array
    {
        $rates = array_filter($rates, static fn (BigDecimal $rate): bool => $rate->isPositive());
        $choices = [[]];
        foreach ($taxes as $ignored) {
            $longer = [];
            foreach ($choices as $choice) {
                foreach (array_diff(array_map(strval(...), array_keys($rates)), $choice) as $key) {
                    $longer[] = [...$choice, $key];
                }
            }
            $choices = $longer;
        }
        $answers = [];
        foreach ($choices as $choice) {
            $bases = array_map(static fn (string $key, int $tax): int => BigDecimal::of($tax)->dividedBy($rates[$key], 0, RoundingMode::HalfUp)->toInt(), $choice, $taxes);
            $lowest = array_key_first($choice);
            foreach ($choice as $index => $key) {
                $lowest = $rates[$key]->isLessThan($rates[$choice[$lowest]]) ? $index : $lowest;
            }
            $bases[$lowest] += $total - array_sum($bases);
            $read = array_map(static fn (int $base, int $tax): ?string => self::rateOf($base, $tax, 1, $rates), $bases, $taxes);
            if ($read === $choice) {
                $answers[] = array_map(static fn (string $key, int $base): array => [$key, $base], $choice, $bases);
            }
        }

        return 1 === \count($answers) ? $answers[0] : null;
    }

    /**
     * The rate whose tax on the base comes nearest the tax booked, within a cent per base line.
     *
     * @param array<string, BigDecimal> $rates
     */
    private static function rateOf(int $base, int $tax, int $baseLines, array $rates): ?string
    {
        if (0 === $base || 0 === $tax || ($base < 0) !== ($tax < 0)) {
            return null;
        }
        $tolerance = max(1, $baseLines);
        $best = null;
        $bestGap = null;
        foreach ($rates as $key => $rate) {
            $expected = BigDecimal::of($base)->multipliedBy($rate)->toScale(0, RoundingMode::HalfUp)->toInt();
            $gap = abs($expected - $tax);
            if ($gap <= $tolerance && (null === $bestGap || $gap < $bestGap)) {
                $best = $key;
                $bestGap = $gap;
            }
        }

        return $best;
    }

    /**
     * @param list<VatLineFact> $base
     * @param list<string>      $euCountries
     */
    private static function reverseOperation(?string $country, array $base, array $euCountries, string $homeCountry): VatOperation
    {
        if (null === $country || $country === $homeCountry) {
            return VatOperation::DomesticReverseCharge;
        }
        $goods = [] !== $base;
        foreach ($base as $line) {
            $isGoods = false;
            foreach (self::GOODS as $prefix) {
                $isGoods = $isGoods || str_starts_with($line->account, $prefix);
            }
            $goods = $goods && $isGoods;
        }
        if (!$goods) {
            return VatOperation::ForeignServices;
        }

        return \in_array($country, $euCountries, true) ? VatOperation::IntraAcquisition : VatOperation::Import;
    }

    private static function country(VatEntryFact $entry): ?string
    {
        foreach ($entry->lines as $line) {
            if (null !== $line->country) {
                return $line->country;
            }
        }

        return null;
    }

    private static function isIndividual(VatEntryFact $entry): bool
    {
        return array_any($entry->lines, static fn (VatLineFact $line): bool => $line->individual);
    }

    /**
     * @param callable(string): bool $accepts
     *
     * @return list<VatLineFact>
     */
    private static function linesOn(VatEntryFact $entry, callable $accepts): array
    {
        return array_values(array_filter($entry->lines, static fn (VatLineFact $line): bool => $accepts($line->account)));
    }

    /**
     * The base lines of an entry - its lines on the classes named -, signed on the side of the operation
     * (credit for a sale, debit for a purchase) through `total()`.
     *
     * @param list<string> $classes
     *
     * @return list<VatLineFact>
     */
    private static function baseLines(VatEntryFact $entry, array $classes, bool $creditSide): array
    {
        $lines = [];
        foreach ($entry->lines as $line) {
            if (\in_array($line->account[0], $classes, true) && !str_starts_with($line->account, '28') && !str_starts_with($line->account, '29')) {
                $lines[] = $creditSide ? new VatLineFact($line->account, $line->credit, $line->debit, $line->country) : $line;
            }
        }

        return $lines;
    }

    /** @param list<VatLineFact> $lines read on the operation's side (debit positive) */
    private static function total(array $lines): int
    {
        return array_sum(array_map(static fn (VatLineFact $line): int => $line->debit - $line->credit, $lines));
    }

    /** @param list<VatLineFact> $lines VAT lines whose tax is on the credit side (collected, due by the buyer) */
    private static function sum(array $lines): int
    {
        return array_sum(array_map(static fn (VatLineFact $line): int => $line->credit - $line->debit, $lines));
    }

    /**
     * @param list<VatLineFact> $baseLines
     * @param list<VatLineFact> $taxLines
     */
    private static function item(VatEntryFact $entry, VatOperation $operation, ?string $rate, int $base, int $tax, array $baseLines, array $taxLines): VatItem
    {
        return new VatItem(
            $operation,
            $rate,
            $base,
            $tax,
            $entry->entryId,
            $entry->document,
            $entry->date,
            $entry->label,
            array_values(array_unique(array_map(static fn (VatLineFact $line): string => $line->account, $baseLines))),
            array_values(array_unique(array_map(static fn (VatLineFact $line): string => $line->account, $taxLines))),
        );
    }

    private static function apart(VatEntryFact $entry, string $reason, int $tax): VatApart
    {
        return new VatApart($entry->entryId, $entry->document, $entry->date, $entry->label, $reason, $tax);
    }
}
