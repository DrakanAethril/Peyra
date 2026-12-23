<?php

declare(strict_types=1);

namespace App\Service\Mission\Preparation;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Mission\AnswerKey\AnswerGestures;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Plays a mission's prelude in a dossier (step 12.4): its date by the one door that moves it (DossierDates), then the
 * gestures of the months before, each by the door its screen uses (AnswerGestures) - in the answer key's copy and in a
 * student's dossier alike, so that both begin the mission in the same state. The caller holds the transaction.
 */
final readonly class MissionPreludes
{
    public function __construct(private EntityManagerInterface $entityManager, private DossierDates $dates, private DossierContext $context, private AnswerGestures $gestures)
    {
    }

    /** @throws \RuntimeException|\InvalidArgumentException what a door refused */
    public function play(Dossier $dossier, MissionPrelude $prelude, User|string $actor, \DateTimeImmutable $now): void
    {
        $gestures = $prelude->read();
        if (null !== $prelude->date) {
            $this->context->within($dossier, fn () => $this->dates->move($dossier, $prelude->date, $actor, $now));
            $this->entityManager->flush();
        }
        if ([] !== $gestures) {
            $this->context->within($dossier, function () use ($dossier, $gestures, $actor, $now): void {
                $this->gestures->play($dossier, $gestures, $actor, $now, MissionPrelude::ORIGIN);
                $this->entityManager->flush();
            });
        }
    }
}
