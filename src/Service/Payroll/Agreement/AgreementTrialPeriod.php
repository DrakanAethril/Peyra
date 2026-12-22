<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\TrialPeriodClause;

/**
 * The trial period a collective agreement allows (clause `trial_period`, step 9A.10; conception § 16.3), pure: what
 * the employee's fiche proposes for a category, and whether the duration the contract writes (« 2 mois », « 6
 * semaines », « 30 jours ») goes beyond the agreement's initial period. The renewal is not a field of the fiche: the
 * contract states it, and the fiche says it.
 */
final class AgreementTrialPeriod
{
    /** The sentence of the fiche for one category: « 2 mois, renouvelable une fois (1 mois au plus) ». */
    public static function proposal(TrialPeriodClause $clause, string $category): ?string
    {
        $terms = $clause->byCategory[$category] ?? null;
        if (null === $terms) {
            return null;
        }

        return $terms['months'].' mois'.(isset($terms['untilCoefficient']) ? \sprintf(' jusqu’au coefficient %d', $terms['untilCoefficient']) : '').($terms['renewalMonths'] > 0 ? \sprintf(', renouvelable une fois (%d mois au plus)', $terms['renewalMonths']) : ', non renouvelable');
    }

    /** The months of the renewal the contract may state, null when the category has none or is unknown. */
    public static function renewalMonths(TrialPeriodClause $clause, string $category): ?int
    {
        $months = $clause->byCategory[$category]['renewalMonths'] ?? 0;

        return $months > 0 ? $months : null;
    }

    /** The fault of a written duration (a month count, weeks or days from the day of hire), null when it holds. */
    public static function fault(TrialPeriodClause $clause, string $category, string $categoryLabel, string $written, \DateTimeImmutable $hiredOn): ?string
    {
        $terms = $clause->byCategory[$category] ?? null;
        if (null === $terms) {
            return null;
        }
        if (1 !== preg_match('/^(\d{1,3})\s*(mois|semaines?|jours?)$/u', mb_strtolower(trim($written)), $found)) {
            return 'Écrivez la durée en mois, en semaines ou en jours (2 mois) : la convention en fixe le plafond.';
        }
        $unit = match (true) {
            'mois' === $found[2] => 'months',
            str_starts_with($found[2], 'semaine') => 'weeks',
            default => 'days',
        };
        $end = $hiredOn->modify(\sprintf('+%d %s', (int) $found[1], $unit));
        if ($end <= $hiredOn->modify(\sprintf('+%d months', $terms['months']))) {
            return null;
        }

        return \sprintf('La convention limite l’essai des %s à %s ; cette durée le dépasse.', mb_strtolower($categoryLabel), self::proposal($clause, $category));
    }
}
