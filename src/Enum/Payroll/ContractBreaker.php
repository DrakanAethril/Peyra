<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/** Who breaks an employment contract (lot 13, § 2.2): said by the reason of the exit, or asked when the fiche does not say. */
enum ContractBreaker: string
{
    case Employer = 'employer';
    case Employee = 'employee';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Employer => 'L’employeur',
            self::Employee => 'Le salarié',
            self::Both => 'Les deux, d’un commun accord',
        };
    }
}
