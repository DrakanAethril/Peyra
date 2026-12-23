<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\EmploymentTerms;
use App\Service\Payroll\Agreement\Clause\WorkingTimeForfaitsClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Who may have the modality of the working time their terms name (step 9C.1, clause `working_time_forfaits`): a category,
 * a salary at least the month's ceiling, a level of the grid - or a yearly salary above twice the annual ceiling instead.
 * The base salary of the contract is what is compared, twelve times over the year. For the « Contrôles » card; pure.
 */
final class AgreementModalityCheck
{
    /**
     * @param BigDecimal $monthlyCeiling the full ceiling of a month (social.pmss)
     *
     * @return list<array{fault: bool, text: string}> none without a modality, a level, or a condition the modality writes
     */
    public static function of(CollectiveAgreement $agreement, ?WorkingTimeForfaitsClause $clause, EmploymentTerms $terms, BigDecimal $monthlyCeiling): array
    {
        $modality = $clause?->modality($terms->getWorkingTimeModality());
        $level = null === $terms->getAgreementLevel() ? null : $agreement->getLevel($terms->getAgreementLevel());
        if (null === $modality || null === $level) {
            return [];
        }
        if (!\in_array($level->category, $modality->categories, true)) {
            return [['fault' => true, 'text' => \sprintf('%s : fermée à la catégorie du niveau %s', $modality->label, $level->code)]];
        }
        $checks = [];
        $salary = $terms->getBaseSalary();
        if (WorkingTimeModality::MONTHLY_CEILING === $modality->minSalary) {
            $met = $salary->toDecimal()->isGreaterThanOrEqualTo($monthlyCeiling);
            $checks[] = ['fault' => !$met, 'text' => \sprintf('%s : salaire de base de %s %s plafond mensuel de la Sécurité sociale (%s)', $modality->label, FrenchFormat::amountInEuros($salary), $met ? 'au moins égal au' : 'sous le', FrenchFormat::amountInEuros(Money::euros($monthlyCeiling)))];
        }
        if (null !== $modality->minLevel) {
            $codes = array_map(static fn (AgreementLevel $known): string => $known->code, $agreement->getLevels());
            $byLevel = array_search($level->code, $codes, true) >= array_search($modality->minLevel, $codes, true);
            $bySalary = WorkingTimeModality::TWICE_ANNUAL_CEILING === $modality->orSalaryAbove && $salary->toDecimal()->isGreaterThan($monthlyCeiling->multipliedBy(2));
            $checks[] = ['fault' => !$byLevel && !$bySalary, 'text' => match (true) {
                $byLevel => \sprintf('%s : ouverte au niveau %s (à partir du niveau %s)', $modality->label, $level->code, $modality->minLevel),
                $bySalary => \sprintf('%s : ouverte par un salaire de base annuel supérieur à deux plafonds annuels de la Sécurité sociale', $modality->label),
                default => \sprintf('%s : fermée au niveau %s, elle demande le niveau %s ou un salaire annuel supérieur à deux plafonds annuels de la Sécurité sociale', $modality->label, $level->code, $modality->minLevel),
            }];
        }

        return $checks;
    }
}
