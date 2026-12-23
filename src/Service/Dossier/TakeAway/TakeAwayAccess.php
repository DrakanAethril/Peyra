<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Security\Voter\DossierVoter;
use App\Service\Exam\ExamLocks;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who may take a dossier away, and when (lot 6, step 6.4, rule 3): whoever reads it now (DossierVoter::VIEW), for
 * their own archive only; never a student while an exam runs - neither the candidate's dossier before their own
 * end, nor any other while they sit one -, and the archive prepared before is not downloaded either. Asked at the
 * request, at the reading and at each download.
 */
final readonly class TakeAwayAccess
{
    public const string EXAM = 'Pendant une épreuve, un dossier ne s’emporte pas : ce sera possible dès que la vôtre sera terminée.';

    public function __construct(private AuthorizationCheckerInterface $authorization, private ExamLocks $exams)
    {
    }

    /** Whether the dossier is one that is taken away: a template or a copy handed out - never a mission's answer key, a restore point nor a Sage deposit. */
    public static function isOffered(Dossier $dossier): bool
    {
        return \in_array($dossier->getKind(), [DossierKind::Template, DossierKind::Student, DossierKind::Group], true) && !$dossier->isBuildReadOnly() && !$dossier->isImporting();
    }

    public function mayRead(Dossier $dossier): bool
    {
        return self::isOffered($dossier) && $this->authorization->isGranted(DossierVoter::VIEW, $dossier);
    }

    /** The sentence that refuses it for now, null when nothing does. */
    public function refusal(Dossier $dossier, User $person, \DateTimeImmutable $now): ?string
    {
        if ($person->isTeacher()) {
            return null;
        }
        $own = $this->exams->of($dossier, $now);

        return (null !== $own && !$own->time->isFinished()) || null !== $this->exams->underWayFor($person, $now) ? self::EXAM : null;
    }
}
