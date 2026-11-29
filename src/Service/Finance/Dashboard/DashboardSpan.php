<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

/** What the dashboard compares (step 5.7): the month, the quarter or the exercise of the dossier's date, each against the one before. */
enum DashboardSpan: string
{
    case Month = 'month';
    case Quarter = 'quarter';
    case Exercise = 'exercise';

    public function label(): string
    {
        return match ($this) {
            self::Month => 'Mois',
            self::Quarter => 'Trimestre',
            self::Exercise => 'Exercice',
        };
    }
}
