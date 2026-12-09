<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\MissionSetups;
use App\Service\Mission\MissionRefused;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The line « Missions » of a construction's automatic check (conception § 17.5.6, step 10.10), each mission the chunk
 * `missions` installed: its answer key recorded; the answer key's own dossier corrected against it without a gap; and
 * the template, as the gift leaves a dossier copied from it - carried to the mission's date, its `setup` played
 * (MissionSetups, step 10.16a) -, holding the entries the answer key started from (its baseline, fingerprint for
 * fingerprint). That gift is rehearsed in a nested transaction rolled back after each mission, the entity manager
 * emptied - the lines after it find the template again by its id. Part of the answer key's home (AnswerKeyStaysHomeTest).
 */
final readonly class BuiltMissionChecks
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionAnswerKeyRepository $answerKeys,
        private DossierCorrections $corrections,
        private MissionStarts $starts,
        private MissionSetups $setups,
        private DossierContext $context,
        private Connection $connection,
    ) {
    }

    /**
     * What fails, in French; empty when every mission passes.
     *
     * @param array<string, int> $missions the missions installed, id by key
     *
     * @return list<string>
     */
    public function faults(int $templateId, array $missions, int $actorId, \DateTimeImmutable $now): array
    {
        $faults = [];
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
                $faults[] = \sprintf('Corrigé contre lui-même, le dossier du corrigé de la mission « %s » montre %s.', $key, 0 === $gaps ? self::missed($comparison->pieces) : $gaps.' '.($gaps > 1 ? 'écarts' : 'écart'));
            }
            $baseline = $answerKey->getBaseline();
            [$fingerprints, $refusal] = $this->asGiven($templateId, $id, $actorId, $now);
            if (null !== $refusal) {
                $faults[] = \sprintf('Donnée à une distribution, la mission « %s » ne se met pas en place : %s', $key, $refusal);
                continue;
            }
            [$missing, $extra] = self::difference($baseline, $fingerprints);
            if ($missing > 0 || $extra > 0) {
                $faults[] = \sprintf('Le modèle, la mission « %s » donnée, n’est pas l’état de départ de son corrigé : %d %s de cet état n’y %s pas, %d %s en plus.', $key, $missing, $missing > 1 ? 'écritures' : 'écriture', $missing > 1 ? 'sont' : 'est', $extra, $extra > 1 ? 'y sont' : 'y est');
            }
        }

        return $faults;
    }

    /**
     * The pièces whose trap the answer key's own dossier leaves unspotted, named with what was to find (recette 10.17:
     * « une pièce piégée non repérée » named none, and the model could only guess).
     */
    public static function missed(PieceComparison $pieces): string
    {
        $named = [];
        foreach ($pieces->findings as $finding) {
            if (!$finding->outcome->isSpotted()) {
                $named[] = \sprintf('%s (%s)', $finding->number, match ($finding->kind) {
                    PieceFinding::SLIP => 'erreur glissée '.($finding->target ?? ''),
                    PieceFinding::DUPLICATE => 'doublon non écarté',
                    default => 'défaut '.($finding->target ?? ''),
                });
            }
        }

        return [] === $named ? 'une pièce piégée non repérée' : 'une pièce piégée non repérée : '.implode(', ', $named);
    }

    /**
     * The template's entries once the mission given (MissionSetups::rehearse()), in a nested transaction rolled back, and
     * what refused; the entity manager emptied after.
     *
     * @return array{list<string>, ?string}
     */
    private function asGiven(int $templateId, int $missionId, int $actorId, \DateTimeImmutable $now): array
    {
        $this->connection->beginTransaction();
        try {
            $template = $this->entityManager->find(Dossier::class, $templateId) ?? throw new \LogicException('The template is checked.');
            $mission = $this->entityManager->find(Mission::class, $missionId) ?? throw new \LogicException('The mission is checked.');
            $actor = $this->entityManager->find(User::class, $actorId) ?? throw new \LogicException('The author checks.');

            return $this->context->within($template, function () use ($template, $mission, $actor, $now): array {
                try {
                    $this->setups->rehearse($template, $mission, $actor, $now);
                } catch (\InvalidArgumentException|MissionRefused|ClosingRefused $refused) {
                    return [[], $refused->getMessage()];
                }

                return [$this->starts->entryFingerprints($template), null];
            });
        } finally {
            $this->connection->rollBack();
            $this->entityManager->clear();
        }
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
