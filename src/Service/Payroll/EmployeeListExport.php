<?php

declare(strict_types=1);

namespace App\Service\Payroll;

use App\Entity\Payroll\Employee;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/** Paie et social › Salariés for the spreadsheet (step 5.7): the employees of the filter with their terms at the dossier's date, hours a number. */
final class EmployeeListExport
{
    /** @param list<Employee> $employees */
    public static function table(array $employees, \DateTimeImmutable $at): ExportTable
    {
        $table = new ExportTable('Salariés', [
            new Column('Matricule', ColumnKind::Code), new Column('Nom', width: 26), new Column('Emploi', width: 26), new Column('Statut', width: 14), new Column('Contrat', width: 10),
            new Column('Temps de travail', width: 16), new Column('Entrée', ColumnKind::Day), new Column('Horaire mensuel (h)', ColumnKind::Number, 14), new Column('Salaire de base', ColumnKind::Amount), new Column('État', width: 12),
        ]);
        foreach ($employees as $employee) {
            $terms = $employee->termsAt($at);
            $table->add([
                $employee->getRegistrationNumber(), $employee->getSortName(), $terms->getJobTitle(), $terms->getStatusLabel(), $employee->getContractType()->label(),
                $terms->getWorkingTime()->label(), $employee->getHiredOn(), $terms->getMonthlyHours(), $terms->getBaseSalary(), $employee->stateAt($at)->label(),
            ]);
        }

        return $table;
    }
}
