<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * The functional balance sheet as a pure function (lot 5, step 5.4a), read on the posts of the balance
 * sheet of step 3.6 (StatementFigures), account by account:
 *
 * - assets at their gross value, every depreciation and impairment among the own resources (the
 *   « amortissements » retreatment); the capital subscribed and not called less the own resources;
 *   the bond redemption premiums (169) less the financial debts;
 * - the uses: fixed assets and the costs spread over several exercises (481) stable; stocks,
 *   advances paid, customers, prepaid charges and the operating receivables (409, 425, 43, 445)
 *   operating; the VAT on fixed assets (44562, as the BTS CG textbooks have it - review 5.8) and the
 *   other receivables (444, 45, 462, 465, 467…) outside operations; marketable
 *   securities and cash at bank active cash;
 * - the resources: equity, other funds and provisions own resources; loans (164 and the other
 *   financial debts) stable; bank overdrafts (51 in credit) passive cash; advances received,
 *   suppliers, tax and social debts but the income tax (444), deferred income operating; debts on
 *   fixed assets, the income tax and the other debts outside operations;
 * - the retreatments: the lease's original value among the stable uses, its accumulated
 *   depreciation among the own resources and the rest among the financial debts; the bills
 *   discounted and not yet due among the operating assets (customers) and the passive cash.
 *
 * Then the working capital (FRNG = stable resources − stable uses), the working capital requirement
 * (BFR, operating and not), and the net cash (TN = active − passive cash), with FRNG − BFR = TN
 * whenever the balance sheet balances.
 */
final class FunctionalBalanceSheet
{
    /** Receivables of « Autres créances » (BG) that belong to operations. */
    public const array OPERATING_RECEIVABLES = ['409', '425', '43', '445'];

    /** Those of them that do not: the VAT on fixed assets, a receivable born of an investment. */
    public const array NON_OPERATING_RECEIVABLES = ['44562'];

    /** Debts of « Dettes fiscales et sociales » (FH) that do not: the income tax. */
    public const array NON_OPERATING_TAX = ['444'];

    public static function compute(StatementFigures $figures, Retreatments $retreatments): FunctionalResult
    {
        /** @var array<string, array<string, array{amount: Money, accounts: list<string>, post: string, label: string}>> $lines */
        $lines = [];
        $add = static function (FunctionalMass $mass, string $key, string $label, string $post, string $number, Money $amount) use (&$lines): void {
            $lines[$mass->value][$key] ??= ['amount' => Money::zero(), 'accounts' => [], 'post' => $post, 'label' => $label];
            $lines[$mass->value][$key]['amount'] = $lines[$mass->value][$key]['amount']->plus($amount);
            if ('' !== $number) {
                $lines[$mass->value][$key]['accounts'][] = $number;
            }
        };

        foreach ($figures->balancePosts as $post => $accounts) {
            $label = $figures->labels[$post] ?? $post;
            $isAsset = \in_array($post, $figures->assetPosts, true);
            foreach ($accounts as $account) {
                if ($account['depreciation']) {
                    $add(FunctionalMass::OwnResources, 'depreciation', 'Amortissements et dépréciations de l’actif', 'actif', $account['number'], $account['amount']);
                    continue;
                }
                [$mass, $sign, $suffix] = $isAsset ? self::asset($post, $account['number']) : self::liability($post, $account['number']);
                $add($mass, $post.$suffix, $label.self::suffixLabel($suffix), $post, $account['number'], $sign < 0 ? $account['amount']->negated() : $account['amount']);
            }
        }

        if (!$retreatments->leaseOrigin->isZero() || !$retreatments->leaseAccumulated->isZero()) {
            $add(FunctionalMass::StableUses, 'lease', 'Biens pris en crédit-bail (valeur d’origine)', 'retraitement', '', $retreatments->leaseOrigin);
            $add(FunctionalMass::OwnResources, 'lease', 'Amortissements du crédit-bail (cumul théorique)', 'retraitement', '', $retreatments->leaseAccumulated);
            $add(FunctionalMass::FinancialDebts, 'lease', 'Crédit-bail : part non amortie (valeur d’origine − amortissements)', 'retraitement', '', $retreatments->leaseDebt());
        }
        if (!$retreatments->discountedBills->isZero()) {
            $add(FunctionalMass::OperatingAssets, 'bills', 'Effets escomptés non échus', 'retraitement', '', $retreatments->discountedBills);
            $add(FunctionalMass::CashLiabilities, 'bills', 'Effets escomptés non échus', 'retraitement', '', $retreatments->discountedBills);
        }

        $masses = [];
        foreach (FunctionalMass::cases() as $mass) {
            $rows = [];
            foreach ($lines[$mass->value] ?? [] as $line) {
                $source = 'retraitement' === $line['post'] ? 'retraitement' : ('actif' === $line['post'] ? 'amortissements et dépréciations, comptes ' : 'poste '.$line['post'].', comptes ').implode(', ', array_unique($line['accounts']));
                $rows[] = new AnalysisLine($line['label'], $line['amount'], $source);
            }

            $masses[$mass->value] = new FunctionalMassAmounts($mass, $rows, Money::sum(array_map(static fn (AnalysisLine $row): Money => $row->amount, $rows)));
        }

        return new FunctionalResult($masses, $figures->gap);
    }

    /** @return array{0: FunctionalMass, 1: int, 2: string} where a gross asset account goes, its sign, the key's suffix */
    private static function asset(string $post, string $number): array
    {
        return match (true) {
            'AA' === $post => [FunctionalMass::OwnResources, -1, ''],
            'CB' === $post => [FunctionalMass::FinancialDebts, -1, ''],
            'BG' === $post => StatementFigures::starts($number, self::OPERATING_RECEIVABLES) && !StatementFigures::starts($number, self::NON_OPERATING_RECEIVABLES) ? [FunctionalMass::OperatingAssets, 1, ':exploitation'] : [FunctionalMass::OtherAssets, 1, ':hors'],
            \in_array($post, ['BA', 'BB', 'BC', 'BD', 'BE', 'BF', 'BH'], true) => [FunctionalMass::OperatingAssets, 1, ''],
            \in_array($post, ['BJ', 'BK', 'BM'], true) => [FunctionalMass::CashAssets, 1, ''],
            \in_array($post, ['BI', 'BL', 'CC'], true) => [FunctionalMass::OtherAssets, 1, ''],
            default => [FunctionalMass::StableUses, 1, ''],
        };
    }

    /** @return array{0: FunctionalMass, 1: int, 2: string} */
    private static function liability(string $post, string $number): array
    {
        return match (true) {
            str_starts_with($post, 'D'), str_starts_with($post, 'E') => [FunctionalMass::OwnResources, 1, ''],
            'FC' === $post => str_starts_with($number, '51') ? [FunctionalMass::CashLiabilities, 1, ':banque'] : [FunctionalMass::FinancialDebts, 1, ''],
            \in_array($post, ['FA', 'FB', 'FD'], true) => [FunctionalMass::FinancialDebts, 1, ''],
            'FH' === $post => StatementFigures::starts($number, self::NON_OPERATING_TAX) ? [FunctionalMass::OtherLiabilities, 1, ':impot'] : [FunctionalMass::OperatingLiabilities, 1, ''],
            \in_array($post, ['FF', 'FG', 'FK'], true) => [FunctionalMass::OperatingLiabilities, 1, ''],
            default => [FunctionalMass::OtherLiabilities, 1, ''],
        };
    }

    private static function suffixLabel(string $suffix): string
    {
        return match ($suffix) {
            ':exploitation' => ' (d’exploitation)',
            ':hors' => ' (hors exploitation)',
            ':banque' => ' : concours bancaires courants et soldes créditeurs de banque',
            ':impot' => ' : impôt sur les bénéfices',
            default => '',
        };
    }
}
