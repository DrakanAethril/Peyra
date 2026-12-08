<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Repository\Mission\MissionAnswerKeyRepository;

/**
 * What may be said of an answer key outside its own screen (step 2.9b), and nothing of its content:
 * whether a mission has one recorded (« Sans corrigé, la correction comparée ne proposera rien. »),
 * which mission a teacher's answer key copy belongs to (its ribbon), and which copy a mission's is (deleted with
 * the mission, step 10.P).
 */
final readonly class AnswerKeyStatus
{
    public function __construct(private MissionAnswerKeyRepository $answerKeys)
    {
    }

    public function isRecorded(Mission $mission): bool
    {
        return $this->answerKeys->findOneByMission($mission)?->isRecorded() ?? false;
    }

    /** The teacher's copy the mission's answer key is played in, if one was made and still exists. */
    public function copyOf(Mission $mission): ?Dossier
    {
        return $this->answerKeys->findOneByMission($mission)?->getDossier();
    }

    public function missionOf(Dossier $dossier): ?Mission
    {
        return $this->answerKeys->findOneByDossier($dossier)?->getMission();
    }
}
