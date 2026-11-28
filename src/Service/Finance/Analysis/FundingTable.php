<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * The funding table of the PCG and the cash flow table as a pure function (lot 5, step 5.4b), read on
 * two balance sheets - the exercise's and the one before (the previous exercise's, or the opening
 * balance) - and the exercise's income statement, without retreatment (as the PCG draws them):
 *
 * - dividends = result before (post DJ) + result of the exercise − result in the balance sheet now −
 *   change of reserves and retained earnings (DE to DI): what left the result and went to no reserve;
 * - acquisitions = change of the gross stable uses + book value of the assets sold (657, 6671) +
 *   depreciation and provisions charged (681, 686, 687) − written back (781, 786, 787) − change of the
 *   depreciation and provisions in the balance sheet: the gross value of what was sold comes back;
 * - disposals = their price (757, 7671); investment subsidies received = change of DK + the share
 *   taken to the result (747); capital = change of the other own resources; financial debts = their
 *   net change (new loans and repayments are not told apart by two balance sheets).
 *
 * Then the change of the working capital (resources − uses), which equals FRNG now − FRNG before,
 * its use (changes of the BFR and of the net cash), and the cash flows - activity (CAF − change of the
 * BFR), investment, financing -, whose sum equals the change of the net cash. Both are identities.
 */
final class FundingTable
{
    public const array RESERVES = ['DE', 'DF', 'DG', 'DH', 'DI'];
    public const array PROVISIONS = ['DL', 'EA', 'EB'];

    public static function compute(StatementFigures $now, StatementFigures $before, Money $caf): FundingResult
    {
        $functionalNow = FunctionalBalanceSheet::compute($now, Retreatments::none());
        $functionalBefore = FunctionalBalanceSheet::compute($before, Retreatments::none());

        $groups = static function (StatementFigures $figures, FunctionalResult $functional): array {
            $provisions = $figures->gross(...self::PROVISIONS)->plus($figures->depreciation());
            $reserves = $figures->gross(...self::RESERVES);
            $result = $figures->gross('DJ');
            $subsidies = $figures->gross('DK');

            return [
                'provisions' => $provisions,
                'reserves' => $reserves,
                'result' => $result,
                'subsidies' => $subsidies,
                'capital' => $functional->total(FunctionalMass::OwnResources)->minus($provisions)->minus($reserves)->minus($result)->minus($subsidies),
                'debts' => $functional->total(FunctionalMass::FinancialDebts),
                'uses' => $functional->total(FunctionalMass::StableUses),
            ];
        };
        $a = $groups($now, $functionalNow);
        $b = $groups($before, $functionalBefore);
        $change = static fn (string $key): Money => $a[$key]->minus($b[$key]);

        $charged = $now->accounts(['681', '686', '687']);
        $written = $now->accounts(['781', '786', '787']);
        $sold = $now->accounts(['657', '6671']);
        $price = $now->accounts(['757', '7671']);
        $dividends = $b['result']->plus($now->balance('RN'))->minus($a['result'])->minus($change('reserves'));
        $acquisitions = $change('uses')->plus($sold)->plus($charged)->minus($written)->minus($change('provisions'));
        $subsidies = $change('subsidies')->plus($now->accounts(['747']));
        $capital = $change('capital');
        $debts = $change('debts');
        $zero = Money::zero();
        $positive = static fn (Money $amount): Money => $amount->isPositive() ? $amount : $zero;
        $negative = static fn (Money $amount): Money => $amount->isNegative() ? $amount->negated() : $zero;

        $uses = [
            new AnalysisLine('Distributions mises en paiement au cours de l’exercice', $dividends, 'résultat au bilan précédent + résultat de l’exercice − résultat au bilan − variation des réserves et du report à nouveau'),
            new AnalysisLine('Acquisitions d’éléments de l’actif immobilisé', $acquisitions, 'variation des emplois stables bruts + valeurs comptables des éléments cédés (657, 6671) + dotations (681, 686, 687) − reprises (781, 786, 787) − variation des amortissements, dépréciations et provisions'),
            new AnalysisLine('Réduction des capitaux propres', $negative($capital), 'baisse du capital et des autres fonds propres'),
            new AnalysisLine('Remboursements de dettes financières', $negative($debts), 'baisse nette des dettes financières stables'),
        ];
        $resources = [
            new AnalysisLine('Capacité d’autofinancement de l’exercice', $caf, 'méthode additive', 'funding.CAF'),
            new AnalysisLine('Cessions d’éléments de l’actif immobilisé', $price, 'prix de cession (757, 7671)'),
            new AnalysisLine('Augmentation des capitaux propres', $positive($capital), 'hausse du capital et des autres fonds propres'),
            new AnalysisLine('Subventions d’investissement reçues', $subsidies, 'variation des subventions d’investissement (DK) + quote-part virée au résultat (747)'),
            new AnalysisLine('Augmentation des dettes financières', $positive($debts), 'hausse nette des dettes financières stables'),
        ];
        $usesTotal = Money::sum(array_map(static fn (AnalysisLine $line): Money => $line->amount, $uses));
        $resourcesTotal = Money::sum(array_map(static fn (AnalysisLine $line): Money => $line->amount, $resources));

        $operating = $functionalNow->operatingRequirement()->minus($functionalBefore->operatingRequirement());
        $other = $functionalNow->otherRequirement()->minus($functionalBefore->otherRequirement());
        $cash = $functionalNow->netCash()->minus($functionalBefore->netCash());
        $allocation = [
            new AnalysisLine('Variation du besoin en fonds de roulement d’exploitation', $operating, 'BFRE − BFRE précédent (un besoin si positif, un dégagement si négatif)', 'funding.dBFRE'),
            new AnalysisLine('Variation du besoin en fonds de roulement hors exploitation', $other, 'BFRHE − BFRHE précédent', 'funding.dBFRHE'),
            new AnalysisLine('Variation de la trésorerie nette', $cash, 'trésorerie nette − trésorerie nette précédente', 'funding.dTN'),
        ];

        $activity = [
            new AnalysisLine('Capacité d’autofinancement', $caf, 'méthode additive'),
            new AnalysisLine('Variation du BFR d’exploitation', $operating->negated(), '− (BFRE − BFRE précédent)'),
            new AnalysisLine('Variation du BFR hors exploitation', $other->negated(), '− (BFRHE − BFRHE précédent)'),
        ];
        $investment = [
            new AnalysisLine('Acquisitions d’immobilisations', $acquisitions->negated(), 'tableau de financement'),
            new AnalysisLine('Cessions d’immobilisations', $price, 'prix de cession (757, 7671)'),
        ];
        $financing = [
            new AnalysisLine('Dividendes versés', $dividends->negated(), 'tableau de financement'),
            new AnalysisLine('Augmentation ou réduction des capitaux propres', $capital, 'variation du capital et des autres fonds propres'),
            new AnalysisLine('Subventions d’investissement reçues', $subsidies, 'tableau de financement'),
            new AnalysisLine('Emprunts nouveaux moins remboursements', $debts, 'variation nette des dettes financières stables'),
        ];

        return new FundingResult(
            $uses,
            $usesTotal,
            $resources,
            $resourcesTotal,
            $functionalBefore->workingCapital(),
            $functionalNow->workingCapital(),
            $allocation,
            $activity,
            $investment,
            $financing,
            $functionalBefore->netCash(),
            $functionalNow->netCash(),
            $now->gap->isZero() && $before->gap->isZero(),
        );
    }
}
