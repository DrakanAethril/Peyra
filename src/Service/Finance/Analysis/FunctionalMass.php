<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

/** The masses of the functional balance sheet (step 5.4a), in the order they are drawn. */
enum FunctionalMass: string
{
    case StableUses = 'ES';
    case OperatingAssets = 'ACE';
    case OtherAssets = 'ACHE';
    case CashAssets = 'TA';
    case OwnResources = 'RP';
    case FinancialDebts = 'DF';
    case OperatingLiabilities = 'PCE';
    case OtherLiabilities = 'PCHE';
    case CashLiabilities = 'TP';

    public function label(): string
    {
        return match ($this) {
            self::StableUses => 'Emplois stables',
            self::OperatingAssets => 'Actif circulant d’exploitation',
            self::OtherAssets => 'Actif circulant hors exploitation',
            self::CashAssets => 'Trésorerie active',
            self::OwnResources => 'Ressources propres',
            self::FinancialDebts => 'Dettes financières stables',
            self::OperatingLiabilities => 'Passif circulant d’exploitation',
            self::OtherLiabilities => 'Passif circulant hors exploitation',
            self::CashLiabilities => 'Trésorerie passive',
        };
    }

    public function isUse(): bool
    {
        return \in_array($this, [self::StableUses, self::OperatingAssets, self::OtherAssets, self::CashAssets], true);
    }
}
