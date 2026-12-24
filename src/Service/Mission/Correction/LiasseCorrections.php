<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Tax\LiasseFilingRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Tax\Liasse\LiasseForms;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Liasse\LiasseWorkbench;

/**
 * The tax return of a mission corrected by comparison (step 3.7b; « au niveau 0 : correction par
 * comparaison à la correction de mission »): the return the student filed on the portal - read in their
 * dossier at its « Rendu » point, else as it stands, like DossierCorrections - against the answer key's,
 * the one filed in the answer key's dossier or, without one, the return its books feed. Case by case,
 * the 2050 to 2057, the 2059-A's lines of both and the 2065's frame C; only the cases that differ are listed. Nothing when neither
 * the student nor the answer key filed one: a mission without the return says nothing of it. Part of the answer
 * key's home: only the teacher's correction screen calls it.
 *
 * @phpstan-type LiasseCorrection array{filed: ?array{number: string, filedOn: \DateTimeImmutable}, reference: ?string, rows: list<array{code: string, form: string, label: string, filed: int, expected: int}>, compared: int}
 */
final readonly class LiasseCorrections
{
    public function __construct(
        private MissionAnswerKeyRepository $answerKeys,
        private MissionProgressRepository $progress,
        private LiasseFilingRepository $filings,
        private Liasses $liasses,
        private RegulatoryReader $regulatory,
        private DossierContext $context,
    ) {
    }

    /** @return LiasseCorrection|null null when neither the student nor the answer key has a return */
    public function compare(MissionAssignment $assignment, Dossier $dossier): ?array
    {
        if ($assignment->getMission()->isOnSage()) {
            // A mission played on Sage compares its entries only (step 8.7).
            return null;
        }
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        $source = null !== $point && $point->isReady() ? $point->getSnapshot() : $dossier;
        $filed = $this->context->within($source, function () use ($source): ?array {
            $filing = $this->filings->findLatest($source);

            return null === $filing ? null : ['number' => $filing->getNumber(), 'filedOn' => $filing->getFiledOn(), 'values' => $filing->getDeclared(), 'end' => $filing->getExercise()->getEndsOn()];
        });

        $copy = $this->answerKeys->findOneByMission($assignment->getMission())?->getDossier();
        $reference = null === $copy ? null : $this->context->within($copy, function () use ($copy, $filed): ?array {
            $filing = $this->filings->findLatest($copy);
            if (null !== $filing) {
                return ['source' => 'Liasse déposée dans le dossier du corrigé', 'values' => $filing->getDeclared(), 'end' => $filing->getExercise()->getEndsOn()];
            }
            $exercise = null === $filed ? null : $this->liasses->exercise($copy);
            $bench = null === $exercise || !$this->liasses->isBuiltFor($copy) ? null : $this->liasses->workbench($copy, $exercise, true, true);

            return null === $bench ? null : ['source' => 'Liasse que donnent les comptes du dossier du corrigé', 'values' => $bench->values, 'end' => $bench->exercise->getEndsOn()];
        });
        if (null === $filed && null === $reference) {
            return null;
        }

        $forms = LiasseForms::of($this->regulatory->of($dossier)->at(($reference ?? $filed)['end']), LiasseForms::disposalsIn(($filed['values'] ?? []) + ($reference['values'] ?? [])));
        $compared = null === $filed || null === $reference ? ['rows' => [], 'compared' => 0] : self::rows($forms, $filed['values'], $reference['values']);

        return [
            'filed' => null === $filed ? null : ['number' => $filed['number'], 'filedOn' => $filed['filedOn']],
            'reference' => $reference['source'] ?? null,
            'rows' => $compared['rows'],
            'compared' => $compared['compared'],
        ];
    }

    /**
     * The comparison itself, pure: every case of the 2050 to 2053 and the 2065's frame C, the ones that
     * differ in the forms' order.
     *
     * @param array<string, int> $filed    what the student filed, by case
     * @param array<string, int> $expected the answer key's, by case
     *
     * @return array{rows: list<array{code: string, form: string, label: string, filed: int, expected: int}>, compared: int}
     */
    public static function rows(LiasseForms $forms, array $filed, array $expected): array
    {
        $rows = [];
        $compared = 0;
        foreach ($forms->forms as $form) {
            foreach ($form->lines() as $line) {
                foreach ($line->presentCodes() as $code) {
                    ++$compared;
                    if (($filed[$code] ?? 0) !== ($expected[$code] ?? 0)) {
                        $rows[] = ['code' => $code, 'form' => $form->key, 'label' => $line->label, 'filed' => $filed[$code] ?? 0, 'expected' => $expected[$code] ?? 0];
                    }
                }
            }
        }
        foreach ($forms->result2065 as $role => $label) {
            ++$compared;
            $key = LiasseWorkbench::key2065($role);
            if (($filed[$key] ?? 0) !== ($expected[$key] ?? 0)) {
                $rows[] = ['code' => '', 'form' => '2065', 'label' => $label, 'filed' => $filed[$key] ?? 0, 'expected' => $expected[$key] ?? 0];
            }
        }

        return ['rows' => $rows, 'compared' => $compared];
    }
}
