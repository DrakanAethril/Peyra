<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/** Where the cause of an anomaly of the social portal is corrected: at its source, and on the declaration only for what was typed there, an event's dates (lot 13, § 3). */
enum SocialCorrection
{
    case Employee;
    case Payslip;
    case Company;
    /** The list of the events reported. */
    case Reports;
    /** The report itself, typed again. */
    case Report;
}
