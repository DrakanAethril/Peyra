<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Entity\Dossier\Exercise;

/**
 * The exercise the inventory work is done for (step 3.5), pure: the oldest exercise still open whose
 * last day the dossier's date has reached - inventory work is done after the year's end, in the weeks
 * that follow -, else the open exercise holding the dossier's date (its work is prepared, its entries
 * wait for its last day), else none.
 */
final class InventoryExercise
{
    /** @param list<Exercise> $exercises */
    public static function of(array $exercises, \DateTimeImmutable $dossierDate): ?Exercise
    {
        $open = array_values(array_filter($exercises, static fn (Exercise $exercise): bool => !$exercise->isClosed()));
        usort($open, static fn (Exercise $a, Exercise $b): int => $a->getStartsOn() <=> $b->getStartsOn());
        foreach ($open as $exercise) {
            if ($exercise->getEndsOn() <= $dossierDate) {
                return $exercise;
            }
        }
        foreach ($open as $exercise) {
            if ($exercise->contains($dossierDate)) {
                return $exercise;
            }
        }

        return null;
    }
}
