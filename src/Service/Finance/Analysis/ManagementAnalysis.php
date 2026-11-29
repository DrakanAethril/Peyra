<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * The management side of the financial analysis as a pure function (lot 5, step 5.4a), read on the
 * financial statements of step 3.6 (StatementFigures):
 *
 * - the intermediate management balances of the PCG, as 3.6 computes them;
 * - the balances retreated: the external staff (621) joins the staff costs (value added up, EBE
 *   unchanged); the lease payments leave the external charges (value added and EBE up), their
 *   depreciation part joins the depreciation charges and their interest part the financial charges
 *   (operating result up by the interest, current result before tax unchanged);
 * - the self-financing capacity (« CAF ») both ways - from the EBE (« soustractive ») and from the
 *   result (« additive ») -, the two of which agree;
 * - the sharing of the value added: the staff, the State, the lenders, and what is left to the company
 *   and its partners.
 *
 * The CAF's accounts carry over articles 842-2 of the earlier PCG onto the accounts of the PCG 2025
 * (unverified, A-VERIFIER.md): disposals are 757/657 and 7671/6671, the share of investment subsidies
 * 747, and there are no « transferts de charges » any more.
 */
final class ManagementAnalysis
{
    /** The CAF from the EBE: label, sign, account prefixes, prefixes left out. */
    public const array SUBTRACTIVE = [
        ['Autres produits d’exploitation', 1, ['75'], ['755', '757']],
        ['Autres charges d’exploitation', -1, ['65'], ['655', '657']],
        ['Quotes-parts de résultat sur opérations faites en commun (produits)', 1, ['755'], []],
        ['Quotes-parts de résultat sur opérations faites en commun (charges)', -1, ['655'], []],
        ['Produits financiers (sauf cessions)', 1, ['76'], ['7671']],
        ['Charges financières (sauf cessions)', -1, ['66'], ['6671']],
        ['Produits exceptionnels', 1, ['77'], []],
        ['Charges exceptionnelles', -1, ['67'], []],
        ['Participation des salariés aux résultats', -1, ['691'], []],
        ['Impôts sur les bénéfices', -1, ['69'], ['691']],
    ];

    /** The CAF from the result of the exercise. */
    public const array ADDITIVE = [
        ['Dotations aux amortissements, dépréciations et provisions', 1, ['681', '686', '687'], []],
        ['Reprises sur amortissements, dépréciations et provisions', -1, ['781', '786', '787'], []],
        ['Valeurs comptables des éléments d’actif cédés', 1, ['657', '6671'], []],
        ['Produits des cessions d’éléments d’actif', -1, ['757', '7671'], []],
        ['Quote-part des subventions d’investissement virée au résultat', -1, ['747'], []],
    ];

    public static function compute(StatementFigures $figures, Retreatments $retreatments): ManagementResult
    {
        $sig = [];
        foreach ($figures->balanceRows as $code => $row) {
            $sig[] = new AnalysisLine($row['label'], $figures->balance($code), $row['formula'], 'sig.'.$code);
        }

        $va = $figures->balance('VAJ');
        $ebe = $figures->balance('EBE');
        $rex = $figures->balance('REX');
        $rcai = $figures->balance('RCAI');
        $staff = $figures->lines('SG', 'SH');
        $depreciation = $figures->lines('SI', 'SJ', 'SK', 'SL');
        $financial = $figures->lines('VA', 'VB', 'VC', 'VD', 'VE');
        $external = $figures->lines('SE');
        $staffOut = $retreatments->externalStaff;
        $lease = $retreatments->leasePayments;
        $retreated = [
            self::retreated('Autres achats et charges externes', $external, $staffOut->plus($lease)->negated(), 'moins le personnel extérieur et les redevances de crédit-bail', null),
            self::retreated('Valeur ajoutée', $va, $staffOut->plus($lease), 'VA + personnel extérieur + redevances de crédit-bail', 'retreated.VA'),
            self::retreated('Charges de personnel', $staff, $staffOut, 'salaires et cotisations + personnel extérieur', null),
            self::retreated('Excédent brut d’exploitation', $ebe, $lease, 'EBE + redevances de crédit-bail (le personnel extérieur passe de la VA aux charges de personnel : sans effet)', 'retreated.EBE'),
            self::retreated('Dotations aux amortissements, dépréciations et provisions', $depreciation, $retreatments->leaseDepreciation, 'dotations + dotation théorique du crédit-bail', null),
            self::retreated('Résultat d’exploitation', $rex, $retreatments->leaseInterest(), 'résultat d’exploitation + redevances − dotation théorique du crédit-bail', 'retreated.REX'),
            self::retreated('Charges financières', $financial, $retreatments->leaseInterest(), 'charges financières + part financière des redevances (redevances − dotation théorique)', null),
            self::retreated('Résultat courant avant impôts', $rcai, Money::zero(), 'inchangé : la part financière du crédit-bail quitte le résultat d’exploitation pour le résultat financier', 'retreated.RCAI'),
        ];

        [$subtractive, $fromEbe] = self::caf($figures, 'Excédent brut d’exploitation', $ebe, self::SUBTRACTIVE);
        [$additive, $fromResult] = self::caf($figures, 'Résultat de l’exercice', $figures->balance('RN'), self::ADDITIVE);

        $subsidies = $figures->accounts(['74'], ['747']);
        $people = [
            ['personnel', 'Personnel', $staff, 'charges de personnel (salaires et cotisations sociales)'],
            ['state', 'État', $figures->lines('SF')->minus($subsidies), 'impôts, taxes et versements assimilés − subventions d’exploitation (74 sauf 747)'],
            ['lenders', 'Prêteurs', $figures->accounts(['661']), 'charges d’intérêts (661)'],
        ];
        $rest = $va;
        $sharing = [];
        foreach ($people as [$key, $label, $amount, $formula]) {
            $rest = $rest->minus($amount);
            $sharing[] = new ValueAddedShare($key, $label, $amount, AnalysisRounding::percent($amount, $va), $formula);
        }
        $sharing[] = new ValueAddedShare('company', 'Entreprise et associés', $rest, AnalysisRounding::percent($rest, $va), 'valeur ajoutée − personnel − État − prêteurs');

        return new ManagementResult($sig, $retreated, $subtractive, $fromEbe, $additive, $fromResult, $va, $sharing, $figures->gap);
    }

    /**
     * @param list<array{0: string, 1: int, 2: list<string>, 3: list<string>}> $terms
     *
     * @return array{0: list<AnalysisLine>, 1: Money}
     */
    private static function caf(StatementFigures $figures, string $startLabel, Money $start, array $terms): array
    {
        $lines = [new AnalysisLine($startLabel, $start, 'solde intermédiaire de gestion')];
        $total = $start;
        foreach ($terms as [$label, $sign, $prefixes, $except]) {
            $amount = $figures->accounts($prefixes, $except);
            $total = $sign < 0 ? $total->minus($amount) : $total->plus($amount);
            $formula = ($sign < 0 ? '− ' : '+ ').'comptes '.implode(', ', $prefixes).([] === $except ? '' : ' sauf '.implode(', ', $except));
            $lines[] = new AnalysisLine($label, $sign < 0 ? $amount->negated() : $amount, $formula);
        }

        return [$lines, $total];
    }

    private static function retreated(string $label, Money $pcg, Money $change, string $formula, ?string $cell): RetreatedLine
    {
        return new RetreatedLine($label, $pcg, $change, $pcg->plus($change), $formula, $cell);
    }
}
