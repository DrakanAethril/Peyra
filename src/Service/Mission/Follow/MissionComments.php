<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionComment;
use App\Enum\Audit\AuditAction;
use App\Service\Audit\AuditTrail;
use App\Service\Exam\ExamLocks;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of a teacher's comment on a dossier of a mission (step 2.10): a text of 1 to 2 000
 * characters, a line of the dossier's trail, read by the student in the mission's panel. Who may
 * is the controller's question (the follow-up's, DistributionVoter). Flushed here. Never on the mission
 * of an exam, before, during or after it (lot 6, step 6.1c): the teacher writes in the correction.
 */
final readonly class MissionComments
{
    public const string EXAM = 'Une épreuve ne reçoit aucun commentaire : vous écrivez au candidat dans la correction.';

    public function __construct(private EntityManagerInterface $entityManager, private AuditTrail $trail, private ExamLocks $exams)
    {
    }

    /** @throws MissionRefused */
    public function post(MissionAssignment $assignment, Dossier $dossier, string $body, User $teacher, \DateTimeImmutable $now): MissionComment
    {
        if (null !== $this->exams->examOf($assignment)) {
            throw MissionRefused::of(['body' => self::EXAM]);
        }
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
