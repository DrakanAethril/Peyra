<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

use App\Service\Payroll\Engine\PayslipPresence;
use App\Service\Payroll\Plan\PayrollItemSpec;

/**
 * What the quantity of a line of gross pay counts, as a filing reads it (lot 13, §§ 4.1 and 5.1): the hours of the
 * contract, the overtime inside them every month (structural, step 9D.2), those on top of it, the paid break of the contract's hours, which is salary but no work (step 9E.1), an absence taken off, or the days of the month outside the contract. Read on what the
 * rubrique stands on, never on its code, and frozen with it (FiledItem): the plan may change afterwards.
 */
enum FiledHours: string
{
    case Contract = 'contract';
    case Structural = 'structural';
    case PaidBreak = 'paid_break';
    case Overtime = 'overtime';
    case Absence = 'absence';
    case Outside = 'outside';

    public static function of(PayrollItemSpec $spec): ?self
    {
        return match (true) {
            PayrollBase::StructuralHours === $spec->base => self::Structural,
            PayrollBase::PaidBreak === $spec->base => self::PaidBreak,
            PayslipPresence::isSalary($spec) => self::Contract,
            PayrollBase::EntryExitDays === $spec->base => self::Outside,
            PayslipPresence::isAbsence($spec) => self::Absence,
            self::isOvertime($spec) => self::Overtime,
            default => null,
        };
    }

    /** What the salary of a month pays: the contract's hours, structural overtime and paid break included. */
    public function isSalary(): bool
    {
        return \in_array($this, [self::Contract, self::Structural, self::PaidBreak], true);
    }

    /** Hours paid on top of the contract's: not the premium of a public holiday, whose hours the salary already pays. */
    private static function isOvertime(PayrollItemSpec $spec): bool
    {
        $rate = $spec->employeeRate;

        return PayrollItemKind::Gross === $spec->kind && PayrollBase::EnteredHours === $spec->base && (PayrollRateSource::HourlyRateWithPremium === $rate->getSource()
            || (PayrollRateSource::Agreement === $rate->getSource() && AgreementClauseType::OvertimeBands->value === $rate->getReferenceKey()));
    }
}
