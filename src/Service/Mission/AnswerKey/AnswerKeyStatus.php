<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Enum\Mission\BuiltMissionPlay;
use App\Repository\Mission\MissionAnswerKeyRepository;

/**
 * What may be said of an answer key outside its own screen (step 2.9b), and nothing of its content:
 * whether a mission has one recorded (« Sans corrigé, la correction comparée ne proposera rien. »),
 * which mission a teacher's answer key copy belongs to (its ribbon), and which copy a mission's is (deleted with
 * the mission, step 10.P); whether it waits for « J'ai relu le corrigé » and what that refuses (step 10.16b).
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

    /** Recorded by Peyra from Claude's gestures and not yet read again by its author (step 10.16b). */
    public function awaitsReview(Mission $mission): bool
    {
        return $this->answerKeys->findOneByMission($mission)?->awaitsReview() ?? false;
    }

    /** Recorded and reviewed - at the screen, by the review, or by the publication of the construction that built it. */
    public function isReviewed(Mission $mission): bool
    {
        $answerKey = $this->answerKeys->findOneByMission($mission);

        return null !== $answerKey && $answerKey->isRecorded() && !$answerKey->awaitsReview();
    }

    /**
     * Why the mission may not be given for its answer key's sake (step 10.16b): Peyra still plays it, the play stopped,
     * or it waits for its author's review. Null when nothing of it stops the gift - a mission written at the screen may be
     * given without an answer key, as before.
     */
    public function giftRefusal(Mission $mission): ?string
    {
        return match (true) {
            BuiltMissionPlay::Waiting === $mission->getBuiltPlay() => 'Peyra joue encore le corrigé de cette mission : elle se donne une fois ce corrigé enregistré et relu.',
            BuiltMissionPlay::Failed === $mission->getBuiltPlay() => 'Le jeu du corrigé de cette mission s’est arrêté sur un refus : elle ne se donne pas avant d’avoir un corrigé.',
            $this->awaitsReview($mission) => 'Le corrigé de cette mission a été enregistré par Peyra à partir des gestes de Claude : relisez-le (onglet Corrigé, « J’ai relu le corrigé ») avant de la donner.',
            default => null,
        };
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
