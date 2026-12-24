<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Service\Payroll\Agreement\Clause\ApprenticePayClause;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * An apprentice's salary against the share the agreement gives (clause `apprentice_pay`, step 9C.5), for the « Contrôles »
 * card, beside the law's line: the law stays the floor, and is said to apply where the agreement's amount is lower. Under
 * 1979 (step 9D.1) the share is at every age of the higher of the SMIC and the minimum of the level the year of contract gives. Pure.
 */
final class AgreementApprenticePay
{
    /**
     * @param AgreementMinimum         $minimum  the level of the job aimed at, or the one the clause gives that year of contract (ApprenticePayClause::levelOf())
     * @param Money                    $legal    the law's minimum for this apprentice
     * @param array{year: int, age: int} $standing PayslipControls::apprenticeStanding()
     *
     * @return array{fault: bool, text: string}|null null without the clause
     */
    public static function of(CollectiveAgreement $agreement, ?ApprenticePayClause $clause, AgreementMinimum $minimum, Money $baseSalary, BigDecimal $smicMonthly, Money $legal, array $standing): ?array
    {
        $percent = $clause?->percentFor($standing['age'], $standing['year'], $agreement->getLevel($minimum->level)->category ?? '');
        if (null === $percent) {
            return null;
        }
        $onLevel = ($standing['age'] >= 21 || null !== $clause->levelOf($standing['year'])) && $minimum->aboveSmic && $minimum->fullTime->toDecimal()->isGreaterThan($smicMonthly);
        $least = Money::euros(($onLevel ? $minimum->fullTime->toDecimal() : $smicMonthly)->multipliedBy($percent)->dividedBy(100, 2, RoundingMode::HalfUp));
        $share = \sprintf('(%s %s, %s)', FrenchFormat::percent($percent), $onLevel ? 'du minimum du niveau '.$minimum->level : 'du SMIC', FrenchFormat::amountInEuros($least));
        if ($least->compareTo($legal) < 0) {
            return ['fault' => false, 'text' => \sprintf('Minimum de la convention pour un apprenti %s sous le minimum légal : la loi s’applique', $share)];
        }
        if ($baseSalary->compareTo($least) >= 0) {
            return ['fault' => false, 'text' => \sprintf('Salaire d’apprenti au moins égal au minimum de la convention %s', $share)];
        }

        return ['fault' => true, 'text' => \sprintf('Salaire d’apprenti de %s sous le minimum de la convention %s : à revoir dans la fiche du salarié', FrenchFormat::amountInEuros($baseSalary), $share)];
    }
}
