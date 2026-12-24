<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\TrialPeriodClause;

/**
 * The trial period a collective agreement allows (clause `trial_period`, step 9A.10; conception § 16.3), pure: what
 * the employee's fiche proposes for a category, and whether the duration the contract writes (« 2 mois », « 6
 * semaines », « 30 jours ») goes beyond the agreement's initial period. The renewal is not a field of the fiche: the
 * contract states it, and the fiche says it. A category whose text gives one period per range of coefficients (1486,
 * art. 3.4: the ETAM) is read at the level's coefficient; without one, its ranges are all listed and nothing is refused.
 * A level whose trial the text does not renew (1979, art. 13: I-1) has no renewal; the proposal of its category names it. A longer
 * period two parties may agree on (2216, the executives: six months) is accepted, its renewal ending where the usual one does; a
 * renewal written beside the duration is refused (step 9E.4).
 */
final class AgreementTrialPeriod
{
    /** The sentence of the fiche for one category: « 2 mois, renouvelable une fois (1 mois au plus) ». */
    public static function proposal(TrialPeriodClause $clause, string $category, ?int $coefficient = null): ?string
    {
        $terms = self::terms($clause, $category, $coefficient);
        if (null !== $terms) {
            $never = $terms['notRenewableLevels'] ?? [];

            return self::sentence($terms).([] === $never ? '' : \sprintf(', sauf au niveau %s, non renouvelable', implode(', ', $never)));
        }
        $ranges = $clause->rangesByCategory[$category] ?? [];

        return [] === $ranges ? null : implode(', puis ', array_map(self::sentence(...), $ranges));
    }

    /**
     * The months of the renewal the contract may state, null when the category has none or is unknown.
     *
     * @param ?string $written the duration the contract writes: beyond the usual one, what it adds is taken off the renewal (2216, eight months in all)
     */
    public static function renewalMonths(TrialPeriodClause $clause, string $category, ?int $coefficient = null, ?string $level = null, ?string $written = null): ?int
    {
        $terms = self::terms($clause, $category, $coefficient);
        if (null === $terms || \in_array($level, $terms['notRenewableLevels'] ?? [], true)) {
            return null;
        }
        $duration = self::duration($written ?? '');
        $longer = isset($terms['monthsByAgreement']) && 'months' === ($duration[1] ?? null) ? max(0, $duration[0] - $terms['months']) : 0;
        $months = $terms['renewalMonths'] - $longer;

        return $months > 0 ? $months : null;
    }

    /** The fault of a written duration (a month count, weeks or days from the day of hire), null when it holds. */
    public static function fault(TrialPeriodClause $clause, string $category, string $categoryLabel, string $written, \DateTimeImmutable $hiredOn, ?int $coefficient = null, ?string $level = null): ?string
    {
        $terms = self::terms($clause, $category, $coefficient);
        if (null === $terms) {
            return null;
        }
        $never = 0 === $terms['renewalMonths'] || \in_array($level, $terms['notRenewableLevels'] ?? [], true);
        if (1 === preg_match('/renouvel/iu', $written) && 1 !== preg_match('/non renouvelable/iu', $written)) {
            return $never
                ? \sprintf('La convention ne prévoit pas de renouvellement de l’essai %s : écrivez la durée seule.', $terms['renewalMonths'] > 0 ? 'à ce niveau' : 'des '.mb_lcfirst($categoryLabel))
                : 'Écrivez la durée seule (2 mois) : le contrat ajoute de lui-même le renouvellement que la convention permet.';
        }
        $duration = self::duration($written);
        if (null === $duration) {
            return 'Écrivez la durée en mois, en semaines ou en jours (2 mois) : la convention en fixe le plafond.';
        }
        $end = $hiredOn->modify(\sprintf('+%d %s', ...$duration));
        if ($end <= $hiredOn->modify(\sprintf('+%d months', $terms['monthsByAgreement'] ?? $terms['months']))) {
            return null;
        }

        return \sprintf('La convention limite l’essai des %s à %s ; cette durée le dépasse.', mb_lcfirst($categoryLabel), self::sentence($never ? ['renewalMonths' => 0] + $terms : $terms));
    }

    /** @return ?array{int, string} the number and its unit, « months », « weeks » or « days »; null when it is not a duration */
    private static function duration(string $written): ?array
    {
        if (1 !== preg_match('/^(\d{1,3})\s*(mois|semaines?|jours?)$/u', mb_strtolower(trim($written)), $found)) {
            return null;
        }

        return [(int) $found[1], match (true) {
            'mois' === $found[2] => 'months',
            str_starts_with($found[2], 'semaine') => 'weeks',
            default => 'days',
        }];
    }

    /**
     * The category's period, or the one of the range its coefficient falls in; null without either.
     *
     * @return ?array{months: int, renewalMonths: int, fromCoefficient?: ?int, untilCoefficient?: ?int, monthsByAgreement?: int, notRenewableLevels?: list<string>}
     */
    private static function terms(TrialPeriodClause $clause, string $category, ?int $coefficient): ?array
    {
        if (isset($clause->byCategory[$category])) {
            return $clause->byCategory[$category];
        }
        foreach (null === $coefficient ? [] : $clause->rangesByCategory[$category] ?? [] as $range) {
            if ($coefficient >= ($range['fromCoefficient'] ?? 0) && $coefficient <= ($range['untilCoefficient'] ?? \PHP_INT_MAX)) {
                return $range;
            }
        }

        return null;
    }

    /** @param array{months: int, renewalMonths: int, fromCoefficient?: ?int, untilCoefficient?: ?int, monthsByAgreement?: int, notRenewableLevels?: list<string>} $terms */
    private static function sentence(array $terms): string
    {
        return $terms['months'].' mois'
            .(isset($terms['fromCoefficient']) ? \sprintf(' à partir du coefficient %d', $terms['fromCoefficient']) : '')
            .(isset($terms['untilCoefficient']) ? \sprintf(' jusqu’au coefficient %d', $terms['untilCoefficient']) : '')
            .(isset($terms['monthsByAgreement']) ? \sprintf(' (%d au plus par accord particulier)', $terms['monthsByAgreement']) : '')
            .($terms['renewalMonths'] > 0 ? \sprintf(', renouvelable une fois (%d mois au plus)', $terms['renewalMonths']) : ', non renouvelable');
    }
}
