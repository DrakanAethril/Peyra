<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\DismissalIndemnityClause;
use App\Service\Payroll\Agreement\Clause\RetirementIndemnityClause;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The indemnities of rupture a collective agreement sets (clauses `dismissal_indemnity` and `retirement_indemnity`,
 * step 9A.11; conception § 16.3), pure, next to the law's (PayslipSeverance, lot 4):
 *
 * - **a dismissal**: the right opened by a seniority in months on the day of the notification, the amount on the
 *   seniority at the end of the notice (as the law reads them) - months of salary a year, band by band (« 1/5 de mois
 *   par année jusqu'à 10 ans, 1/3 de 11 à 20 ans, 1/2 au-delà »), the complete months of an incomplete year in
 *   proportion, at most the cap - or one rate for every year, given by the whole seniority (`$byTotalSeniority`, 1486: « pour
 *   une ancienneté égale ou supérieure à 2 ans : 1/3 de mois pour chaque année de présence ») -; on the reference salary the
 *   clause names (`best_of_12_or_3`: the law's, entered on the last payslip; `average_12_months_with_contract_bonuses`:
 *   its own, entered beside it, reference());
 * - **a voluntary retirement**: the months of salary of the last threshold reached in completed years, or a base and so
 *   much for each complete year beyond (`base_plus_per_year`, 787, step 9B.3: on the last monthly salary);
 * - **a mise à la retraite**: the form `legal_dismissal` is the legal dismissal indemnity itself, `conventional_dismissal` at
 *   least the agreement's (1486).
 *
 * The rule `highest_with_legal`: the higher of the law's and the agreement's is paid, the law's on a tie; it is the
 * « montant conventionnel » the exemptions of PayslipSeverance stand on.
 */
final class AgreementSeverance
{
    public const string HIGHEST_WITH_LEGAL = 'highest_with_legal';
    public const string LEGAL_DISMISSAL = 'legal_dismissal';
    public const string CONVENTIONAL_DISMISSAL = 'conventional_dismissal';
    public const string AVERAGE_12_MONTHS = 'average_12_months_with_contract_bonuses';

    /**
     * Months of salary of a dismissal indemnity, null when the right is not open.
     *
     * @return ?array{months: BigRational, uncapped: BigRational, bands: list<array{monthsPerYear: BigRational, seniorityMonths: int}>}
     */
    public static function dismissalMonths(DismissalIndemnityClause $clause, int $seniorityAtNotification, int $seniorityAtEnd): ?array
    {
        if ($seniorityAtNotification < $clause->seniorityMonths) {
            return null;
        }
        $total = BigRational::zero();
        $bands = [];
        foreach ($clause->bands as $band) {
            $from = $band['fromYears'] * 12;
            $to = null === $band['toYears'] ? $seniorityAtEnd : min($seniorityAtEnd, $band['toYears'] * 12);
            $within = max(0, $to - $from);
            if ($clause->byTotalSeniority) {
                $within = $seniorityAtEnd >= $from && (null === $band['toYears'] || $seniorityAtEnd < $band['toYears'] * 12) ? $seniorityAtEnd : 0;
            }
            if (0 === $within) {
                continue;
            }
            $total = $total->plus($band['monthsPerYear']->multipliedBy($within)->dividedBy(12));
            $bands[] = ['monthsPerYear' => $band['monthsPerYear'], 'seniorityMonths' => $within];
        }

        return ['months' => null !== $clause->capMonths && $total->isGreaterThan($clause->capMonths) ? $clause->capMonths : $total, 'uncapped' => $total, 'bands' => $bands];
    }

    /**
     * Months of salary of a voluntary retirement: the last threshold reached in completed years - or the base, plus
     * so much for each complete year from the one the clause names -, null under the clause's seniority or before its
     * first threshold.
     *
     * @return ?array{months: BigRational, fromYears: int}
     */
    public static function departureMonths(RetirementIndemnityClause $clause, int $completedYears): ?array
    {
        if ($completedYears < $clause->departureSeniorityYearsMin) {
            return null;
        }
        if (null !== $clause->departureBaseMonths && null !== $clause->departurePerYearMonths && null !== $clause->departurePerYearFrom) {
            $beyond = max(0, $completedYears - $clause->departurePerYearFrom + 1);

            return ['months' => $clause->departureBaseMonths->plus($clause->departurePerYearMonths->multipliedBy($beyond)), 'fromYears' => $clause->departureSeniorityYearsMin];
        }
        $reached = null;
        foreach ($clause->departureThresholds as $threshold) {
            if ($threshold['years'] <= $completedYears) {
                $reached = ['months' => $threshold['months'], 'fromYears' => $threshold['years']];
            }
        }

        return $reached;
    }

    /** The reference salary times the months, rounded once to the cent. */
    public static function amount(Money $reference, BigRational $months): Money
    {
        return Money::euros($reference->toDecimal()->toBigRational()->multipliedBy($months)->toScale(2, RoundingMode::HalfUp));
    }

    /** The agreement's amount is paid when it is the higher (`highest_with_legal`), the law's on a tie. */
    public static function agreementWins(string $rule, Money $legal, Money $agreement): bool
    {
        return self::HIGHEST_WITH_LEGAL === $rule && $agreement->compareTo($legal) > 0;
    }

    /**
     * The salary the agreement's months multiply, and the words that name it: its own average of twelve months when the
     * clause has one and it was entered, else the reference salary of the law.
     *
     * @return array{0: Money, 1: string}
     */
    public static function reference(?string $form, Money $legal, ?Money $conventional): array
    {
        if (self::AVERAGE_12_MONTHS !== $form) {
            return [$legal, 'salaire de référence : celui de l’indemnité légale'];
        }
        $rule = 'le douzième des douze mois qui précèdent la notification, primes du contrat comprises, sans les majorations d’heures supplémentaires ni les indemnités de déplacement';

        return null === $conventional
            ? [$legal, 'salaire de référence : celui de l’indemnité légale, le salaire de référence conventionnel n’étant pas saisi ('.$rule.')']
            : [$conventional, 'salaire de référence conventionnel : '.$rule];
    }

    /**
     * The conventional dismissal indemnity and how it was found; zero when the right is not open.
     *
     * @param string $base what the salary is (reference())
     *
     * @return array{amount: Money, text: string}
     */
    public static function dismissal(DismissalIndemnityClause $clause, string $idcc, int $seniorityAtNotification, int $seniorityAtEnd, Money $reference, string $base = 'salaire de référence : celui de l’indemnité légale'): array
    {
        $months = self::dismissalMonths($clause, $seniorityAtNotification, $seniorityAtEnd);
        if (null === $months) {
            return ['amount' => Money::zero(), 'text' => \sprintf('Indemnité conventionnelle de licenciement (IDCC %s) : moins de %d mois d’ancienneté à la notification, pas d’indemnité.', $idcc, $clause->seniorityMonths)];
        }
        $amount = self::amount($reference, $months['months']);
        $terms = implode(' + ', array_map(static fn (array $band): string => \sprintf('%s × %d mois', self::fraction($band['monthsPerYear']), $band['seniorityMonths']), $months['bands']));
        $cap = null !== $clause->capMonths && $months['uncapped']->isGreaterThan($clause->capMonths)
            ? \sprintf(' = %s mois, plafonnés à %s mois : %s × %s', self::months($months['uncapped']), self::months($clause->capMonths), FrenchFormat::amountInEuros($reference), self::months($clause->capMonths))
            : '';
        $scale = implode(', ', array_map(static fn (array $band): string => match (true) {
            null !== $band['toYears'] && $clause->byTotalSeniority => \sprintf('%s sous %d ans d’ancienneté', self::fraction($band['monthsPerYear']), $band['toYears']),
            null !== $band['toYears'] => \sprintf('%s de %d à %d ans', self::fraction($band['monthsPerYear']), $band['fromYears'], $band['toYears']),
            $clause->byTotalSeniority => \sprintf('%s à partir de %d ans, toutes les années comptées', self::fraction($band['monthsPerYear']), $band['fromYears']),
            default => \sprintf('%s au-delà de %d ans', self::fraction($band['monthsPerYear']), $band['fromYears']),
        }, $clause->bands));

        return ['amount' => $amount, 'text' => \sprintf(
            'Indemnité conventionnelle de licenciement (IDCC %s) : %s × (%s) ÷ 12%s = %s (au moins %d mois d’ancienneté à la notification ; mois de salaire par année : %s, les mois complets au prorata%s ; %s).',
            $idcc,
            FrenchFormat::amountInEuros($reference),
            $terms,
            $cap,
            FrenchFormat::amountInEuros($amount),
            $clause->seniorityMonths,
            $scale,
            null === $clause->capMonths ? '' : \sprintf(' ; au plus %s mois', self::months($clause->capMonths)),
            $base,
        )];
    }

    /**
     * The conventional voluntary retirement indemnity and how it was found, null under the clause's seniority.
     *
     * @param string $base what the salary is made of, when it is not the reference salary of the law
     *
     * @return ?array{amount: Money, months: BigRational, text: string}
     */
    public static function departure(RetirementIndemnityClause $clause, string $idcc, int $completedYears, Money $reference, string $base = ''): ?array
    {
        $months = self::departureMonths($clause, $completedYears);
        if (null === $months) {
            return null;
        }
        $amount = self::amount($reference, $months['months']);

        return ['amount' => $amount, 'months' => $months['months'], 'text' => \sprintf(
            'Indemnité conventionnelle de départ à la retraite (IDCC %s) : %s × %s mois = %s (%d ans d’ancienneté ; %s%s).',
            $idcc,
            FrenchFormat::amountInEuros($reference),
            self::months($months['months']),
            FrenchFormat::amountInEuros($amount),
            $completedYears,
            null !== $clause->departureBaseMonths && null !== $clause->departurePerYearMonths
                ? \sprintf('%s mois à partir de %d ans, plus %s mois par année complète au-delà', self::months($clause->departureBaseMonths), $clause->departureSeniorityYearsMin, self::months($clause->departurePerYearMonths))
                : implode(', ', array_map(static fn (array $threshold): string => \sprintf('%s mois à partir de %d ans', self::months($threshold['months']), $threshold['years']), $clause->departureThresholds)),
            '' === $base ? '' : ' ; '.$base,
        )];
    }

    /** The sentence that says which of the two is paid. */
    public static function choice(bool $agreementWins, Money $legal, Money $agreement): string
    {
        return $agreementWins
            ? \sprintf('La plus forte est versée : la conventionnelle (%s contre %s de légale).', FrenchFormat::amountInEuros($agreement), FrenchFormat::amountInEuros($legal))
            : \sprintf('La plus forte est versée : la légale (%s contre %s de conventionnelle).', FrenchFormat::amountInEuros($legal), FrenchFormat::amountInEuros($agreement));
    }

    /** « 1/5 », « 1/2 », « 1 » (a rational is kept in lowest terms). */
    private static function fraction(BigRational $value): string
    {
        return $value->toString();
    }

    private static function months(BigRational $value): string
    {
        return FrenchFormat::number($value->toScale(2, RoundingMode::HalfUp)->strippedOfTrailingZeros());
    }
}
