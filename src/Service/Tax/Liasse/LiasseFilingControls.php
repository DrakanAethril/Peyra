<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Portal\PortalFault;

/**
 * What the simulated tax portal checks of a tax return before accepting it (step 3.7b), pure - what the
 * portal sees, never the books: the exercise is over on the day of filing, and the controls the
 * millésime marks `portal` hold (the balance sheet balances, the 2053's result is the 2051's). The other
 * controls are Peyra's, shown before filing as the level decides.
 */
final class LiasseFilingControls
{
    /**
     * @param array<string, int> $values the completed cases filed
     *
     * @return list<PortalFault> empty: the portal accepts
     */
    public static function check(LiasseForms $forms, array $values, \DateTimeImmutable $exerciseEnd, \DateTimeImmutable $filedOn): array
    {
        $faults = [];
        if ($filedOn <= $exerciseEnd) {
            $faults[] = new PortalFault('LIA-E01', \sprintf('Exercice non clos : la liasse de l’exercice clos le %s se dépose à partir du %s.', FrenchFormat::date($exerciseEnd), FrenchFormat::date($exerciseEnd->modify('+1 day'))), 'La liasse déclare les comptes d’un exercice terminé : elle se dépose après sa clôture, avant l’échéance de mai. Avancez la date du dossier.');
        }
        foreach (LiasseCalculator::checks($forms, $values) as $check) {
            if ($check->rule->portal && !$check->holds()) {
                $faults[] = new PortalFault('LIA-E02', \sprintf('%s : %s € d’un côté, %s € de l’autre.', $check->rule->label, FrenchFormat::wholeEuros($check->left), FrenchFormat::wholeEuros($check->right)), 'Le portail refuse une liasse dont les tableaux se contredisent. Reprenez les cases en cause (avec leur justification) ou corrigez la comptabilité, puis déposez de nouveau.');
            }
        }

        return $faults;
    }
}
