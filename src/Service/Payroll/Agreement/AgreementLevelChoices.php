<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;

/**
 * What the employee's fiche reads of an agreement's grid (conception § 16.2), pure: the levels grouped by
 * category for the select, the classification a level proposes, and the warning when the status
 * « cadre » is not the one of the level's category (it changes the contributions).
 */
final class AgreementLevelChoices
{
    /** @return list<array{value: string, label: string, group: string}> the grid in the file's order, each level under its category */
    public static function options(CollectiveAgreement $agreement): array
    {
        $categories = [];
        foreach ($agreement->getCategories() as $category) {
            $categories[$category->code] = $category->label;
        }
        $options = [];
        foreach ($agreement->getLevels() as $level) {
            $options[] = ['value' => $level->code, 'label' => $level->code.' · '.$level->label, 'group' => $categories[$level->category] ?? $level->category];
        }

        return $options;
    }

    /** « Niveau 3 échelon 2 (coefficient 225) »: what the free classification is filled with when left empty. */
    public static function classification(CollectiveAgreement $agreement, string $levelCode): ?string
    {
        $level = $agreement->getLevel($levelCode);
        if (null === $level) {
            return null;
        }

        return null === $level->coefficient ? $level->label : \sprintf('%s (coefficient %d)', $level->label, $level->coefficient);
    }

    /** The category of a level of the grid, null when the code is none of them. */
    public static function categoryOf(CollectiveAgreement $agreement, ?string $levelCode): ?AgreementCategory
    {
        $level = null === $levelCode || '' === $levelCode ? null : $agreement->getLevel($levelCode);
        foreach (null === $level ? [] : $agreement->getCategories() as $category) {
            if ($category->code === $level->category) {
                return $category;
            }
        }

        return null;
    }

    /** The sentence to show when the status contradicts the category of the level, or null. */
    public static function statusWarning(CollectiveAgreement $agreement, ?string $levelCode, bool $executive): ?string
    {
        $level = null === $levelCode || '' === $levelCode ? null : $agreement->getLevel($levelCode);
        if (null === $level) {
            return null;
        }
        foreach ($agreement->getCategories() as $category) {
            if ($category->code === $level->category && $category->executive !== $executive) {
                return \sprintf('Le niveau %s relève de la catégorie « %s », %s : le statut choisi est %s, ce qui change les cotisations.', $level->code, $category->label, $category->executive ? 'cadre' : 'non-cadre', $executive ? 'cadre' : 'non-cadre');
            }
        }

        return null;
    }
}
