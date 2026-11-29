<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

/**
 * The fixed indicators of the dossier's dashboard (lot 5, step 5.7; the composable dashboards are
 * postponed, README of the plan § 9 bis), in the order the screen draws them, each with its formula
 * as the lot asks (« chaque tableau donne ses formules et ses sources »).
 */
enum IndicatorKey: string
{
    case Sales = 'sales';
    case Margin = 'margin';
    case Cash = 'cash';
    case Receivables = 'receivables';
    case CustomerDays = 'customer_days';
    case Payables = 'payables';
    case SupplierDays = 'supplier_days';
    case Payroll = 'payroll';

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Chiffre d’affaires HT',
            self::Margin => 'Marge brute',
            self::Cash => 'Trésorerie',
            self::Receivables => 'Encours clients',
            self::CustomerDays => 'Délai de règlement clients',
            self::Payables => 'Encours fournisseurs',
            self::SupplierDays => 'Délai de règlement fournisseurs',
            self::Payroll => 'Masse salariale',
        };
    }

    public function formula(): string
    {
        return match ($this) {
            self::Sales => 'Crédits moins débits des comptes 70 sur la période',
            self::Margin => 'Chiffre d’affaires HT − achats consommés (comptes 601, 602, 603, 607, 6091, 6092, 6097) sur la période',
            self::Cash => 'Solde des comptes 51 (banques, concours bancaires) et 53 (caisse) à la fin de la période',
            self::Receivables => 'Solde débiteur net des comptes 411, 413, 416 et 418 (créances TTC) à la fin de la période',
            self::CustomerDays => 'Encours clients ÷ (chiffre d’affaires HT × (1 + taux normal de TVA)) × jours de la période, arrondi au jour',
            self::Payables => 'Solde créditeur net des comptes 401, 403 et 408 (dettes TTC) à la fin de la période',
            self::SupplierDays => 'Encours fournisseurs ÷ (achats HT des comptes 60 hors 603, 61 et 62 × (1 + taux normal de TVA)) × jours de la période, arrondi au jour',
            self::Payroll => 'Débits moins crédits des comptes 64 (rémunérations et charges sociales) sur la période',
        };
    }

    /** The point of a window the figure is read at: over the window, or at its end. */
    public function atEnd(): bool
    {
        return \in_array($this, [self::Cash, self::Receivables, self::Payables], true);
    }

    public function isDays(): bool
    {
        return self::CustomerDays === $this || self::SupplierDays === $this;
    }
}
