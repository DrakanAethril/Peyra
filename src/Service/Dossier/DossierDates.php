<?php

declare(strict_types=1);

namespace App\Service\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierDateChange;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Service\Audit\AuditTrail;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamRefused;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door that moves a dossier's date (conception § 4): a teacher sets it, forwards to play a
 * month or back to replay one. The move is written to the dossier's history (the chip's « trois
 * derniers changements ») and to the audit trail, signed with the teacher's name. The caller
 * checks DossierVoter::SET_DATE and flushes.
 *
 * A date that enters the twelve months after the dossier's last exercise opens that exercise
 * (Exercises::openFollowing(), review 3.9): January is entered before the previous year is closed.
 *
 * The simulated platform then writes the customers' answers the dossier's mission programs and the new
 * date reaches (EInvoicePlatform::deliverDueResponses(), lot 6, step 6.3e), and the suppliers' answers to a
 * suspended invoice the dossier received (deliverSupplierAnswers(), step 6.3g).
 */
final readonly class DossierDates
{
    public function __construct(private EntityManagerInterface $entityManager, private AuditTrail $auditTrail, private Exercises $exercises, private ExamLocks $exams, private EInvoicePlatform $platform)
    {
    }

    /**
     * Null when the dossier is already at that date: nothing is written.
     *
     * @throws ExamRefused once the dossier's exam candidate started (lot 6, step 6.1c)
     */
    public function move(Dossier $dossier, \DateTimeImmutable $to, User|string $by, \DateTimeImmutable $at): ?DossierDateChange
    {
        $refusal = $this->exams->refusal($dossier);
        if (null !== $refusal) {
            throw new ExamRefused($refusal);
        }
        $from = $dossier->getDossierDate();
        $to = $to->setTime(0, 0);
        if ($from->format('Y-m-d') === $to->format('Y-m-d')) {
            return null;
        }
        $change = new DossierDateChange($dossier, $from, $to, $at, $by);
        $this->entityManager->persist($change);
        $dossier->moveDate($to, $at);
        $this->exercises->openFollowing($dossier, $to);
        $this->auditTrail->inDossier(
            $dossier,
            AuditAction::DossierDateMoved,
            $by,
            \sprintf('Date du dossier %s : du %s au %s', $dossier->getName(), $from->format('d/m/Y'), $to->format('d/m/Y')),
            ['dossier' => $dossier->getId(), 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        );
        $this->platform->receiveDue($dossier, $at);
        $this->platform->deliverDueResponses($dossier);
        $this->platform->deliverSupplierAnswers($dossier);

        return $change;
    }
}
