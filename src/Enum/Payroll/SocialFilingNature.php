<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * What a filing on the simulated social portal declares (lot 13, § 5.1): the DSN of a month, or an event reported
 * without waiting for it - a sick leave, an early return from one, the end of a contract. One list of numbers runs
 * across the four.
 */
enum SocialFilingNature: string
{
    case Monthly = 'monthly';
    case SickLeave = 'sick_leave';
    case EarlyReturn = 'return';
    case ContractEnd = 'contract_end';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'DSN du mois',
            self::SickLeave => 'Arrêt de travail',
            self::EarlyReturn => 'Reprise anticipée',
            self::ContractEnd => 'Fin de contrat',
        };
    }

    /** « Signalement d’arrêt de travail »: the nature after « de » or « d’ ». */
    public function inSentence(): string
    {
        return match ($this) {
            self::Monthly => 'DSN du mois',
            self::SickLeave => 'arrêt de travail',
            self::EarlyReturn => 'reprise anticipée',
            self::ContractEnd => 'fin de contrat',
        };
    }
}
