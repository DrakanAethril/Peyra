<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/** Where the cause of an anomaly of the social portal is corrected: never on the declaration, always at its source (lot 13, § 3). */
enum SocialCorrection
{
    case Employee;
    case Payslip;
    case Company;
}
