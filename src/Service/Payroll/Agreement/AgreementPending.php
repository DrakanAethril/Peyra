<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/**
 * What an agreement gives that the payslip does not calculate yet (step 9D.1): its clause is read and shown on the fiche of the
 * agreement, its lines come with a later step. A payslip under such an agreement is incomplete, and its « Contrôles » card says
 * so by a fault, which stops its validation at level B. Read on the clauses' own forms, so that an agreement that has none of
 * them (3222, 787, 1486) says nothing; a step that builds a line removes it here. Pure.
 */
final class AgreementPending
{
    /** @return array{fault: bool, text: string}|null null when the payslip calculates every clause of the agreement */
    public static function of(AgreementTerms $terms): ?array
    {
        $pending = self::list($terms);

        return [] === $pending ? null : ['fault' => true, 'text' => \sprintf('Bulletin incomplet : Peyra ne calcule pas encore %s de la convention (IDCC %s)', self::enumerate($pending), $terms->idcc)];
    }

    /** @return list<string> */
    private static function list(AgreementTerms $terms): array
    {
        return array_values(array_filter([
            null === $terms->overtimeBands()?->structuralHours ? null : 'les heures structurelles et les majorations d’heures',
            null === $terms->mealBenefit() ? null : 'la nourriture',
            null === $terms->publicHolidays()?->guaranteed ? null : 'les jours fériés garantis',
            null === $terms->provident()?->allStaff ? null : 'la prévoyance de branche',
        ]));
    }

    /** @param non-empty-list<string> $words */
    private static function enumerate(array $words): string
    {
        $last = array_pop($words);

        return [] === $words ? $last : implode(', ', $words).' et '.$last;
    }
}
