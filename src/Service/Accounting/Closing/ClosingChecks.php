<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The controls before a closing (step 3.8; design-ux.md §§ 3.2 and 4.8), pure: what refuses it at every
 * level first - ClosingFacts::$refusals -, then, where the level runs them (G, B, A), the brouillard, the
 * bank, the VAT, the payroll (a period), the suspense accounts, the lettering, the VAT, the bank, the
 * balance, the inventory and the corporate tax (an exercise). A failed control blocks at G and B and warns
 * at A; at G each says why it matters. At « Aucun filet » only the refusals remain - the brouillard is
 * then validated by the closing itself, which is its « validation définitive ».
 */
final class ClosingChecks
{
    /** @return list<ClosingCheck> */
    public static function of(ClosingFacts $facts, Assistance $assistance): array
    {
        $checks = [];
        foreach ($facts->refusals as $refusal) {
            $checks[] = new ClosingCheck('Clôture', 'blocking', $refusal);
        }
        if (!$assistance->runsClosingControls()) {
            return $checks;
        }
        $fail = $assistance->blocksClosingControls() ? 'blocking' : 'warning';
        $explain = $assistance->explainsClosingControls();
        $add = static function (string $label, bool $passed, string $passedText, string $failedText, string $why, ?string $route, array $query = []) use (&$checks, $fail, $explain): void {
            /* @var array<string, string> $query */
            $checks[] = new ClosingCheck($label, $passed ? 'passed' : $fail, $passed ? $passedText : $failedText, $explain ? $why : null, $passed ? null : $route, $query);
        };

        $drafts = $facts->drafts;
        $add(
            'Brouillard',
            0 === $drafts,
            'Aucune écriture au brouillard.',
            $assistance->blocksClosingControls()
                ? \sprintf('%s au brouillard : validez-les ou supprimez-les avant de clore.', self::count($drafts, 'écriture', 'écritures'))
                : \sprintf('%s au brouillard %s à la clôture.', self::count($drafts, 'écriture', 'écritures'), $drafts > 1 ? 'seront validées' : 'sera validée'),
            'Une période close ne prend plus d’écriture : ce qui reste au brouillard doit être validé, et la clôture le valide définitivement.',
            'app_accounting_brouillard',
        );
        if (null !== $facts->suspense) {
            $add(
                'Comptes d’attente',
                [] === $facts->suspense,
                'Les comptes d’attente (471 à 475) sont soldés.',
                'Comptes d’attente non soldés : '.implode(', ', array_map(static fn (int|string $number, Money $balance): string => \sprintf('%s (%s %s)', $number, FrenchFormat::amount($balance->abs()), $balance->isNegative() ? 'C' : 'D'), array_keys($facts->suspense), array_values($facts->suspense))).'.',
                'Un compte d’attente range une opération dont on ignore encore l’imputation : à la clôture, chacune a trouvé son compte.',
                'app_accounting_consultation',
                ['account' => (string) array_key_first($facts->suspense)],
            );
        }
        if (null !== $facts->toLetter) {
            $add(
                'Lettrage',
                0 === $facts->toLetter,
                'Aucun compte ne porte de lignes soldées non lettrées.',
                \sprintf('%s %s des lignes qui se soldent sans être lettrées.', self::count($facts->toLetter, 'compte', 'comptes'), $facts->toLetter > 1 ? 'portent' : 'porte'),
                'Le lettrage dit ce qui reste dû : les à-nouveaux reprennent une à une les lignes non lettrées des comptes de tiers.',
                'app_accounting_lettering',
            );
        }
        if (null !== $facts->bank) {
            $add(
                'Rapprochement bancaire',
                [] === $facts->bank,
                'Les comptes bancaires sont rapprochés jusqu’au dernier jour.',
                implode(' ', $facts->bank),
                'Le rapprochement prouve que la banque des livres est celle du relevé : un écart découvert après la clôture ne se corrige plus.',
                'app_bank_reconciliation',
            );
        }
        if (null !== $facts->vat) {
            $add(
                'TVA',
                [] === $facts->vat,
                'Les déclarations de TVA sont déposées et cadrées avec les comptes.',
                implode(' ', $facts->vat),
                'La TVA déclarée doit être celle des comptes 4456 et 4457 : le cadrage le vérifie avant que les écritures ne se figent.',
                'app_tax_vat',
            );
        }
        if (null !== $facts->payroll) {
            $add(
                'Paie',
                [] === $facts->payroll,
                'La paie du mois est close et comptabilisée.',
                implode(' ', $facts->payroll),
                'L’écriture de paie du mois se passe dans la période : une fois celle-ci close, elle n’y entre plus.',
                'app_payroll_payslips',
            );
        }
        if (null !== $facts->debit && null !== $facts->credit) {
            $add(
                'Équilibre',
                $facts->debit->equals($facts->credit),
                \sprintf('La balance est équilibrée : %s au débit comme au crédit.', FrenchFormat::amount($facts->debit)),
                \sprintf('La balance n’est pas équilibrée : %s au débit, %s au crédit.', FrenchFormat::amount($facts->debit), FrenchFormat::amount($facts->credit)),
                'Total des débits et total des crédits sont égaux dans toute comptabilité en partie double : les à-nouveaux en dépendent.',
                'app_closing_statements_trial_balance',
            );
        }
        if (null !== $facts->inventory) {
            $add(
                'Travaux d’inventaire',
                [] === $facts->inventory,
                'Les travaux d’inventaire sont passés.',
                'Reste à passer : '.implode(', ', $facts->inventory).'.',
                'Les écritures d’inventaire rattachent à l’exercice ses charges et ses produits : elles se passent avant la clôture.',
                'app_inventory',
            );
        }
        if (null !== $facts->corporateTax) {
            $add(
                'Impôt sur les sociétés',
                $facts->corporateTax,
                'L’impôt sur les sociétés de l’exercice est comptabilisé.',
                'L’impôt sur les sociétés de l’exercice n’est pas comptabilisé.',
                'L’impôt de l’exercice est une charge de l’exercice : son écriture se passe avant que le résultat ne soit arrêté.',
                'app_tax_corporate_tax',
            );
        }

        return $checks;
    }

    /** @param list<ClosingCheck> $checks */
    public static function blocks(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check->isBlocking()) {
                return true;
            }
        }

        return false;
    }

    private static function count(int $count, string $one, string $many): string
    {
        return \sprintf('%d %s', $count, $count > 1 ? $many : $one);
    }
}
