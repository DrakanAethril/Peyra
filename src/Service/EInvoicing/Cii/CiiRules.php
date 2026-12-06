<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * The rules the simulated platform applies to an invoice (step 6.3b, pure): each one a code and a
 * French sentence (CiiFault), every fault named, in this order -.
 *
 * - the data of the « socle » present: BT-1, 2, 3, 5, 23, 24, the seller's SIREN (BT-30) and country
 *   (BT-40), its VAT number (BT-31) once a VAT category other than O is used, the buyer's SIREN (BT-47)
 *   when the buyer is established in France and its country (BT-55), the totals BT-109, 110, 112 and
 *   115, one VAT breakdown at least;
 * - the sums of the norm EN 16931 (BR-CO-10 to BR-CO-16; numbers and formulas cited from memory, the
 *   norm is not public: A-VERIFIER.md), with the cent of tolerance of the French rule G1.53 between
 *   the totals and the breakdown's bases and VAT - those two read only once a breakdown exists, BG-23 naming its absence;
 * - the number (G1.05: 35 characters at most, letters, digits and - + _ /);
 * - the rates (G1.24: those of `fiscal.einvoicing.vat_rates`), the categories (G2.31), an exempt
 *   breakdown's reason (G1.41);
 * - the SIRENs' form (G1.63: nine digits; whether they exist is the directory's affair).
 */
final class CiiRules
{
    /** Categories that carry no VAT number of the seller: outside the scope of VAT. */
    private const array WITHOUT_VAT_NUMBER = ['O'];

    /**
     * @param list<string> $vatRates   the French rates (G1.24), « 20 », « 5.5 »…
     * @param list<string> $categories the categories admitted (G2.31)
     *
     * @return list<CiiFault>
     */
    public static function check(CiiInvoice $invoice, array $vatRates, array $categories): array
    {
        return [
            ...self::presence($invoice),
            ...self::sums($invoice),
            ...self::number($invoice),
            ...self::rates($invoice, $vatRates),
            ...self::categories($invoice, $categories),
            ...self::sirens($invoice),
        ];
    }

    /** @return list<CiiFault> */
    private static function presence(CiiInvoice $invoice): array
    {
        $usedCategories = array_map(static fn (CiiVatBreakdown $line): string => $line->category, $invoice->vatBreakdown);
        $required = [
            'BT-1' => ['Le numéro de la facture', '' !== $invoice->number],
            'BT-2' => ['La date d’émission', null !== $invoice->issueDate],
            'BT-3' => ['Le type de la facture', '' !== $invoice->typeCode],
            'BT-5' => ['La devise', '' !== $invoice->currency],
            'BT-23' => ['Le cadre de facturation', '' !== $invoice->billingFrame],
            'BT-24' => ['Le profil', '' !== $invoice->profile],
            'BT-30' => ['Le SIREN du vendeur', '' !== ($invoice->seller->siren ?? '')],
            'BT-31' => ['Le numéro de TVA du vendeur', '' !== ($invoice->seller->vatNumber ?? '') || [] === array_diff($usedCategories, self::WITHOUT_VAT_NUMBER)],
            'BT-40' => ['Le pays du vendeur', '' !== ($invoice->seller->address->country ?? '')],
            'BT-47' => ['Le SIREN de l’acheteur, établi en France', '' !== ($invoice->buyer->siren ?? '') || 'FR' !== ($invoice->buyer->address->country ?? null)],
            'BT-55' => ['Le pays de l’acheteur', '' !== ($invoice->buyer->address->country ?? '')],
            'BT-109' => ['Le total hors taxes', null !== $invoice->totals->taxBasisTotal],
            'BT-110' => ['Le total de la TVA', null !== $invoice->totals->taxTotal],
            'BT-112' => ['Le total toutes taxes comprises', null !== $invoice->totals->grandTotal],
            'BT-115' => ['Le montant à payer', null !== $invoice->totals->duePayable],
            'BG-23' => ['La ventilation de la TVA', [] !== $invoice->vatBreakdown],
        ];
        $faults = [];
        foreach ($required as $code => [$what, $present]) {
            if (!$present) {
                $faults[] = new CiiFault($code, \sprintf('%s manque (%s).', $what, $code));
            }
        }

        return $faults;
    }

    /** @return list<CiiFault> */
    private static function sums(CiiInvoice $invoice): array
    {
        $totals = $invoice->totals;
        $faults = [];
        $lines = Money::sum(array_map(static fn (CiiLine $line): Money => $line->total, $invoice->lines));
        $allowances = Money::sum(array_map(static fn (CiiAllowanceCharge $item): Money => $item->amount, array_filter($invoice->allowancesCharges, static fn (CiiAllowanceCharge $item): bool => !$item->charge)));
        $charges = Money::sum(array_map(static fn (CiiAllowanceCharge $item): Money => $item->amount, array_filter($invoice->allowancesCharges, static fn (CiiAllowanceCharge $item): bool => $item->charge)));
        $bases = Money::sum(array_map(static fn (CiiVatBreakdown $line): Money => $line->base, $invoice->vatBreakdown));
        $vat = Money::sum(array_map(static fn (CiiVatBreakdown $line): Money => $line->vat, $invoice->vatBreakdown));

        if (null !== $totals->lineTotal && !$totals->lineTotal->equals($lines)) {
            $faults[] = self::sum('BR-CO-10', 'La somme des lignes', $totals->lineTotal, $lines);
        }
        if (!($totals->allowanceTotal ?? Money::zero())->equals($allowances)) {
            $faults[] = self::sum('BR-CO-11', 'Le total des remises du document', $totals->allowanceTotal ?? Money::zero(), $allowances);
        }
        if (!($totals->chargeTotal ?? Money::zero())->equals($charges)) {
            $faults[] = self::sum('BR-CO-12', 'Le total des frais du document', $totals->chargeTotal ?? Money::zero(), $charges);
        }
        if (null !== $totals->taxBasisTotal && null !== $totals->lineTotal) {
            $expected = $totals->lineTotal->minus($totals->allowanceTotal ?? Money::zero())->plus($totals->chargeTotal ?? Money::zero());
            if (!$totals->taxBasisTotal->equals($expected)) {
                $faults[] = self::sum('BR-CO-13', 'Le total hors taxes', $totals->taxBasisTotal, $expected, 'la somme des lignes, moins les remises, plus les frais du document');
            }
        }
        if (null !== $totals->taxBasisTotal && [] !== $invoice->vatBreakdown && $totals->taxBasisTotal->minus($bases)->abs()->cents > 1) {
            $faults[] = self::sum('G1.53', 'Le total hors taxes', $totals->taxBasisTotal, $bases, 'la somme des bases de la ventilation de la TVA, à un centime près');
        }
        if (null !== $totals->taxTotal && [] !== $invoice->vatBreakdown && $totals->taxTotal->minus($vat)->abs()->cents > 1) {
            $faults[] = self::sum('BR-CO-14', 'Le total de la TVA', $totals->taxTotal, $vat, 'la somme de la TVA de chaque taux, à un centime près');
        }
        if (null !== $totals->grandTotal && null !== $totals->taxBasisTotal && null !== $totals->taxTotal) {
            $expected = $totals->taxBasisTotal->plus($totals->taxTotal);
            if (!$totals->grandTotal->equals($expected)) {
                $faults[] = self::sum('BR-CO-15', 'Le total toutes taxes comprises', $totals->grandTotal, $expected, 'le total hors taxes plus la TVA');
            }
        }
        if (null !== $totals->duePayable && null !== $totals->grandTotal) {
            $expected = $totals->grandTotal->minus($totals->prepaid ?? Money::zero());
            if (!$totals->duePayable->equals($expected)) {
                $faults[] = self::sum('BR-CO-16', 'Le montant à payer', $totals->duePayable, $expected, 'le total toutes taxes comprises moins ce qui est déjà payé');
            }
        }

        return $faults;
    }

    /** @return list<CiiFault> */
    private static function number(CiiInvoice $invoice): array
    {
        if ('' === $invoice->number || (mb_strlen($invoice->number) <= 35 && 1 === preg_match('#^[A-Za-z0-9+_/-]+$#', $invoice->number))) {
            return [];
        }

        return [new CiiFault('G1.05', \sprintf('Le numéro « %s » ne s’écrit qu’avec 35 caractères au plus : lettres, chiffres et - + _ / (G1.05).', $invoice->number))];
    }

    /**
     * @param list<string> $vatRates
     *
     * @return list<CiiFault>
     */
    private static function rates(CiiInvoice $invoice, array $vatRates): array
    {
        $known = [];
        foreach ($vatRates as $rate) {
            try {
                $known[] = BigDecimal::of($rate);
            } catch (MathException) {
                throw new \InvalidArgumentException(\sprintf('« %s » is not a rate.', $rate));
            }
        }
        $rates = array_merge(
            array_map(static fn (CiiVatBreakdown $line): ?BigDecimal => $line->rate, $invoice->vatBreakdown),
            array_map(static fn (CiiLine $line): ?BigDecimal => $line->rate, $invoice->lines),
        );
        $faults = [];
        $named = [];
        foreach ($rates as $rate) {
            if (null === $rate) {
                continue;
            }
            $key = (string) $rate->strippedOfTrailingZeros();
            $isKnown = false;
            foreach ($known as $candidate) {
                $isKnown = $isKnown || $candidate->isEqualTo($rate);
            }
            if (!$isKnown && !isset($named[$key])) {
                $named[$key] = true;
                $faults[] = new CiiFault('G1.24', \sprintf('Le taux de %s n’est pas un taux de TVA admis en France (G1.24).', FrenchFormat::percent($rate)));
            }
        }

        return $faults;
    }

    /**
     * @param list<string> $categories
     *
     * @return list<CiiFault>
     */
    private static function categories(CiiInvoice $invoice, array $categories): array
    {
        $faults = [];
        $named = [];
        $used = array_merge(
            array_map(static fn (CiiVatBreakdown $line): string => $line->category, $invoice->vatBreakdown),
            array_map(static fn (CiiLine $line): string => $line->category, $invoice->lines),
        );
        foreach ($used as $category) {
            if (!\in_array($category, $categories, true) && !isset($named[$category])) {
                $named[$category] = true;
                $faults[] = new CiiFault('G2.31', \sprintf('La catégorie de TVA « %s » n’est pas admise (G2.31) : %s.', $category, implode(', ', $categories)));
            }
        }
        foreach ($invoice->vatBreakdown as $line) {
            if ('E' === $line->category && null === $line->exemptionReason && null === $line->exemptionCode) {
                $faults[] = new CiiFault('G1.41', 'Une base exonérée (catégorie E) dit le motif de son exonération (G1.41).');
            }
        }

        return $faults;
    }

    /** @return list<CiiFault> */
    private static function sirens(CiiInvoice $invoice): array
    {
        $faults = [];
        foreach (['du vendeur' => $invoice->seller->siren, 'de l’acheteur' => $invoice->buyer->siren] as $who => $siren) {
            if (null !== $siren && '' !== $siren && 1 !== preg_match('/^\d{9}$/', $siren)) {
                $faults[] = new CiiFault('G1.63', \sprintf('Le SIREN %s, « %s », compte neuf chiffres (G1.63).', $who, $siren));
            }
        }

        return $faults;
    }

    private static function sum(string $code, string $what, Money $written, Money $expected, ?string $rule = null): CiiFault
    {
        return new CiiFault($code, \sprintf('%s vaut %s sur la facture, %s attendus%s (%s).', $what, FrenchFormat::amount($written), FrenchFormat::amount($expected), null === $rule ? '' : ' : '.$rule, $code));
    }
}
