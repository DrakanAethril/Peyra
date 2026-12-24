<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Payslip\PayslipElements;

/**
 * What an agreement gives this payslip that Peyra reads and shows on the fiche of the agreement but does not calculate yet (steps
 * 9D.1 and 9E.1): the « Contrôles » card says so by a fault, which stops the validation at level B. Read on the clauses' own forms, so
 * that an agreement that has none of them says nothing, and on what the payslip depends on: a month without sickness is not
 * incomplete because the sick pay is not built. The step that builds a line removes it here. Pure.
 */
final class AgreementPending
{
    /** The rubrique of the standard plan a sick leave takes its hours off with. */
    private const string SICK_ABSENCE = '1210';

    /**
     * @param ?AgreementCategory $category the employee's level's; null without a level on the fiche
     * @param ?ExitReason        $exit     why the contract ends this month; null: it does not, or the exit pays nothing (a misconduct)
     * @param int                $age      in years, on the last day of the contract or of the month
     * @param bool               $bonusInPart the contract ends before the annual bonus, which is owed in proportion (AgreementAnnualBonus::isOwedInPart())
     *
     * @return array{fault: bool, text: string}|null null when the payslip calculates every clause it depends on
     */
    public static function of(AgreementTerms $terms, ?AgreementCategory $category, PayslipElements $elements, ?ExitReason $exit, int $age, bool $bonusInPart = false): ?array
    {
        $dismissal = $terms->dismissalIndemnity()?->of($category?->code);
        $isDismissed = \in_array($exit, [ExitReason::PersonalDismissal, ExitReason::EconomicDismissal, ExitReason::ConventionalTermination, ExitReason::MandatoryRetirement], true);
        $pending = array_values(array_filter([
            null !== $terms->minimumWage()?->forfaitDays && true === $category?->executive ? 'le minimum annuel d’un cadre au forfait en jours' : null,
            $terms->has(AgreementClauseType::SickPay) && null === $terms->sickPay() && self::hasSickness($elements) ? 'le maintien de salaire en cas de maladie' : null,
            $isDismissed && false === $dismissal?->isCalculated() ? 'l’indemnité de licenciement des cadres' : null,
            ExitReason::EconomicDismissal === $exit && null !== $dismissal?->economicExtra && $age >= $dismissal->economicExtra['fromAge'] ? 'la majoration d’un licenciement économique' : null,
            ExitReason::Retirement === $exit && false === $terms->retirementIndemnity()?->isCalculated() ? 'l’allocation de départ à la retraite' : null,
            $bonusInPart ? 'la prime annuelle au prorata d’un départ' : null,
        ]));

        return [] === $pending ? null : ['fault' => true, 'text' => \sprintf('Bulletin incomplet : Peyra ne calcule pas encore %s de la convention (IDCC %s)', self::enumerate($pending), $terms->idcc)];
    }

    private static function hasSickness(PayslipElements $elements): bool
    {
        return null !== $elements->sickLeave || false === ($elements->quantities[self::SICK_ABSENCE] ?? null)?->isZero();
    }

    /** @param non-empty-list<string> $words */
    private static function enumerate(array $words): string
    {
        $last = array_pop($words);

        return [] === $words ? $last : implode(', ', $words).' et '.$last;
    }
}
