<?php

declare(strict_types=1);

namespace App\Service\Tax\Portal;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\Ca3Value;
use App\Service\Tax\Vat\VatPeriod;

/**
 * What the simulated tax portal checks of a CA3 before accepting it (step 3.2; design-ux.md § 4.6
 * step 4), pure - what the portal can see, never the books:
 *
 * - the period is over on the day of filing;
 * - every total of the form is the calculation of its lines (« Ligne 16 différente du total… »);
 * - the form's own refusals (a refund over the credit, a negative amount);
 * - the credit carried (line 22) is the one the previous filed return carries (line 27), when
 *   that return was filed on the portal.
 *
 * Filed after its deadline, a return is accepted and marked late: the portal does not refuse it.
 */
final class VatFilingControls
{
    private const array TOTALS = ['gross_vat', 'deductible_vat', 'vat_due', 'credit', 'credit_to_carry', 'net_vat_due'];

    /**
     * @param array<string, Ca3Value> $declared what is filed, line => whole euros, totals included
     * @param ?int                    $previousCarried the credit to carry of the previous return filed on the portal; null when there is none
     * @param bool                    $figures         whether the credit expected is written: false for whoever types the return without the tool's calculation
     *
     * @return list<PortalFault> empty: the portal accepts
     */
    public static function check(Ca3Form $form, array $declared, VatPeriod $period, \DateTimeImmutable $filedOn, ?int $previousCarried, bool $figures = true): array
    {
        $faults = [];
        if ($filedOn <= $period->end) {
            $faults[] = new PortalFault('CA3-E01', \sprintf('Période non échue : la déclaration de %s se dépose à partir du %s.', mb_strtolower($period->label()), FrenchFormat::date($period->end->modify('+1 day'))), 'Une CA3 déclare les opérations d’une période terminée : elle se dépose le mois qui suit, avant l’échéance. Avancez la date du dossier.');
        }
        $recomputed = $form->complete($declared);
        foreach (self::TOTALS as $role) {
            $line = $form->role($role);
            $filed = $declared[$line]->tax ?? 0;
            $expected = $recomputed[$line]->tax ?? 0;
            if ($filed !== $expected) {
                $faults[] = new PortalFault('CA3-E02', \sprintf('Ligne %s différente du calcul de ses lignes : %s € déclarés, %s € attendus.', $line, FrenchFormat::wholeEuros($filed), FrenchFormat::wholeEuros($expected)), 'Le portail recalcule chaque total à partir des lignes saisies. Préparez de nouveau la déclaration : ses totaux suivront ses lignes.');
            }
        }
        foreach ($form->faults($recomputed) as $line => $fault) {
            $faults[] = new PortalFault('CA3-E03', \sprintf('Ligne %s : %s', $line, $fault), 'Le formulaire refuse un remboursement supérieur au crédit et un montant négatif : corrigez la ligne à l’étape « Cadrage et CA3 ».');
        }
        if (null !== $previousCarried) {
            $line = $form->role('previous_credit');
            $carried = $declared[$line]->tax ?? 0;
            if ($carried !== $previousCarried) {
                $faults[] = new PortalFault('CA3-E04', $figures
                    ? \sprintf('Ligne %s : crédit reporté de %s €, la déclaration précédente déposée en reporte %s €.', $line, FrenchFormat::wholeEuros($carried), FrenchFormat::wholeEuros($previousCarried))
                    : \sprintf('Ligne %s : le crédit reporté de %s € n’est pas celui de la déclaration précédente déposée, ligne %s.', $line, FrenchFormat::wholeEuros($carried), $form->role('credit_to_carry')), \sprintf('Le crédit à reporter (ligne %s) d’une déclaration se reprend, à l’euro près, ligne %s de la déclaration suivante : corrigez la ligne %s à l’étape « Cadrage et CA3 ».', $form->role('credit_to_carry'), $line, $line));
            }
        }

        return $faults;
    }
}
