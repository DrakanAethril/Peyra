<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;

/**
 * The employees a change of collective agreement leaves without a level (step 12.1): their terms keep the code of the
 * former grid, which the agreement now applied does not know, so their conventional minimum is not checked and what the
 * agreement gives by category is not calculated. Said on the « Établissement », « Salariés », fiche and payslip screens;
 * nobody is classified by the tool. Pure.
 */
final class AgreementReclassification
{
    /** Whether these terms name no level of the grid of the agreement applied; never without an agreement or a grid. */
    public static function isNeeded(?CollectiveAgreement $agreement, ?string $level): bool
    {
        return null !== $agreement && [] !== $agreement->getLevels() && (null === $level || null === $agreement->getLevel($level));
    }

    /**
     * The employees still there on that day (or to come) with terms to classify again, those in force then or later ones,
     * each with the first such terms.
     *
     * @param list<Employee> $employees
     *
     * @return list<array{employee: Employee, terms: EmploymentTerms}>
     */
    public static function among(?CollectiveAgreement $agreement, array $employees, \DateTimeImmutable $day): array
    {
        $month = $day->modify('first day of this month');
        $found = [];
        foreach ($employees as $employee) {
            if (null !== $employee->getExitOn() && $employee->getExitOn() < $month) {
                continue;
            }
            $current = $employee->termsAt($day);
            foreach ($employee->getTerms() as $terms) {
                if ($terms->getEffectiveFrom() >= $current->getEffectiveFrom() && self::isNeeded($agreement, $terms->getAgreementLevel())) {
                    $found[] = ['employee' => $employee, 'terms' => $terms];
                    break;
                }
            }
        }

        return $found;
    }

    /** Why a payslip's conventional minimum could not be checked, for its « Contrôles » card. */
    public static function uncheckedMinimum(CollectiveAgreement $agreement, ?string $level): string
    {
        return 'Minimum conventionnel non contrôlé : '.match (true) {
            !self::isNeeded($agreement, $level) => \sprintf('la convention IDCC %s n’a pas de salaire minimum pour ce niveau à cette date.', $agreement->getIdcc()),
            null === $level => \sprintf('la fiche n’indique aucun niveau de la convention IDCC %s. Choisissez-le dans la fiche du salarié.', $agreement->getIdcc()),
            default => \sprintf('le niveau %s de la fiche n’est pas dans la grille de la convention IDCC %s. Reclassez le salarié dans sa fiche.', $level, $agreement->getIdcc()),
        };
    }
}
