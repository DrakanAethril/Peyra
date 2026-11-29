<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionComment;
use App\Enum\Audit\AuditAction;
use App\Service\Audit\AuditTrail;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of a teacher's comment on a dossier of a mission (step 2.10): a text of 1 to 2 000
 * characters, a line of the dossier's trail, read by the student in the mission's panel. Who may
 * is the controller's question (the follow-up's, DistributionVoter). Flushed here.
 */
final readonly class MissionComments
{
    public function __construct(private EntityManagerInterface $entityManager, private AuditTrail $trail)
    {
    }

    /** @throws MissionRefused */
    public function post(MissionAssignment $assignment, Dossier $dossier, string $body, User $teacher, \DateTimeImmutable $now): MissionComment
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ('' === $body) {
            throw MissionRefused::of(['body' => 'Écrivez le commentaire.']);
        }
        if (mb_strlen($body) > MissionComment::MAX_LENGTH) {
            throw MissionRefused::of(['body' => \sprintf('Un commentaire tient en %d caractères.', MissionComment::MAX_LENGTH)]);
        }
        $comment = new MissionComment($assignment, $dossier, $teacher, $body, $now);
        $this->entityManager->persist($comment);
        $this->trail->inDossier($dossier, AuditAction::MissionCommentPosted, $teacher, \sprintf('Commentaire sur la mission « %s »', $assignment->getMission()->getTitle()), ['mission' => $assignment->getMission()->getId()]);
        $this->entityManager->flush();

        return $comment;
    }
}
