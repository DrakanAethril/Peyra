<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

/**
 * What changed in the dossier since a DSN was filed (lot 13, § 2.1), pure: the content frozen that day against the one the
 * same month gives today. The screen says it and does nothing more - the student decides whether the filing is to be
 * replaced. Each sentence names who, never what the value should be.
 */
final class MonthlyFilingChanges
{
    /** @return list<string> empty when a filing made today would say the same */
    public static function between(MonthlyFilingContent $filed, MonthlyFilingContent $today): array
    {
        $before = self::byNumber($filed);
        $after = self::byNumber($today);
        $names = ['payslips' => [], 'sheets' => []];
        foreach ($before + $after as $number => $individual) {
            $was = $before[$number] ?? null;
            $is = $after[$number] ?? null;
            if (null === $was || null === $is || $was->pay->toArray() !== $is->pay->toArray()) {
                $names['payslips'][] = $individual->name();
            }
            if (null !== $was && null !== $is && $was->sheet() !== $is->sheet()) {
                $names['sheets'][] = $is->name();
            }
        }
        $said = [];
        if ([] !== $names['payslips']) {
            $many = \count($names['payslips']) > 1;
            $said[] = \sprintf('%d bulletin%s changé depuis le dépôt : %s.', \count($names['payslips']), $many ? 's ont' : ' a', implode(', ', $names['payslips']));
        }
        if ([] !== $names['sheets']) {
            $many = \count($names['sheets']) > 1;
            $said[] = \sprintf('%d fiche%s changé depuis le dépôt : %s.', \count($names['sheets']), $many ? 's de salarié ont' : ' de salarié a', implode(', ', $names['sheets']));
        }
        if ($filed->employer->toArray() !== $today->employer->toArray()) {
            $said[] = 'La fiche de la société ou de l’établissement a changé depuis le dépôt.';
        }
        if ([] === $names['payslips'] && self::bodies($filed) !== self::bodies($today)) {
            $said[] = 'Les organismes sociaux ont changé depuis le dépôt.';
        }

        return $said;
    }

    /** @return array<string, FiledIndividual> */
    private static function byNumber(MonthlyFilingContent $content): array
    {
        $individuals = [];
        foreach ($content->individuals as $individual) {
            $individuals['m'.$individual->number] = $individual;
        }

        return $individuals;
    }

    /** @return list<array<string, mixed>> */
    private static function bodies(MonthlyFilingContent $content): array
    {
        return array_map(static fn (FiledBody $body): array => $body->toArray(), $content->bodies);
    }
}
