<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Repository\Mission\MissionAnswerKeyRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The line « Missions » of a construction's automatic check (conception § 17.5.6, step 10.10), each mission the chunk
 * `missions` installed: its answer key recorded; the answer key's own dossier corrected against it without a gap; and
 * the template, as a distribution copies it - a mission given plays nothing in a student's dossier
 * (MissionAssignments::give()) -, holding the entries the answer key started from (its baseline, fingerprint for
 * fingerprint). A mission whose `setup` is not empty fails that last point by design: its setup is played in the answer
 * key's copy only, so a student's dossier would not find the state the mission starts from (step 10.16 plays it at the
 * gift). Part of the answer key's home (AnswerKeyStaysHomeTest): reads only.
 */
final readonly class BuiltMissionChecks
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionAnswerKeyRepository $answerKeys,
        private DossierCorrections $corrections,
        private MissionStarts $starts,
    ) {
    }

    /**
     * What fails, in French; empty when every mission passes.
     *
     * @param array<string, int>  $missions the missions installed, id by key
     * @param array<string, bool> $setups   whether each mission's document carries a `setup`, by key
     *
     * @return list<string>
     */
    public function faults(Dossier $template, array $missions, array $setups): array
    {
        $faults = [];
        $fingerprints = null;
        foreach ($missions as $key => $id) {
            $mission = $this->entityManager->find(Mission::class, $id);
            if (null === $mission) {
                $faults[] = \sprintf('La mission « %s » n’existe plus.', $key);
                continue;
            }
            $answerKey = $this->answerKeys->findOneByMission($mission);
            if (null === $answerKey || !$answerKey->isRecorded()) {
                $faults[] = \sprintf('Le corrigé de la mission « %s » n’est pas enregistré.', $key);
                continue;
            }
            if (null === $answerKey->getDossier()) {
                $faults[] = \sprintf('Le dossier du corrigé de la mission « %s » a été supprimé.', $key);
                continue;
            }
            $comparison = $this->corrections->compareAnswerKey($mission);
            if (null !== $comparison && (!$comparison->isClean() || [] !== $comparison->entries->extraEntries())) {
                $gaps = \count($comparison->entries->gaps) + \count($comparison->entries->extraEntries()) + \count($comparison->pieces->gaps);
                $faults[] = \sprintf('Corrigé contre lui-même, le dossier du corrigé de la mission « %s » montre %s.', $key, 0 === $gaps ? 'une pièce piégée non repérée' : $gaps.' '.($gaps > 1 ? 'écarts' : 'écart'));
            }
            if ($setups[$key] ?? false) {
                $faults[] = \sprintf('La mission « %s » a une mise en place (`setup`) : Peyra ne la joue que dans le dossier du corrigé, et un dossier d’étudiant à qui la mission serait donnée ne trouverait pas son état de départ. Retire `setup` (revenir avant le morceau `missions`), ou attends que Peyra la joue au don de la mission.', $key);
                continue;
            }
            $fingerprints ??= $this->starts->entryFingerprints($template);
            [$missing, $extra] = self::difference($answerKey->getBaseline(), $fingerprints);
            if ($missing > 0 || $extra > 0) {
                $faults[] = \sprintf('Le modèle n’est plus l’état de départ du corrigé de la mission « %s » : %d %s de cet état n’y %s plus, %d %s en plus.', $key, $missing, $missing > 1 ? 'écritures' : 'écriture', $missing > 1 ? 'sont' : 'est', $extra, $extra > 1 ? 'y sont' : 'y est');
            }
        }

        return $faults;
    }

    /**
     * How many fingerprints of the first list the second lacks, and how many it holds beyond them, each counted as
     * often as it appears.
     *
     * @param list<string> $expected
     * @param list<string> $found
     *
     * @return array{int, int}
     */
    public static function difference(array $expected, array $found): array
    {
        $left = array_count_values($found);
        $missing = 0;
        foreach ($expected as $fingerprint) {
            if (($left[$fingerprint] ?? 0) > 0) {
                --$left[$fingerprint];
            } else {
                ++$missing;
            }
        }

        return [$missing, array_sum($left)];
    }
}
