<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeFacts;

/**
 * The payroll of a mission corrected by comparison (lot 9, step 9A.12; conception § 16.4, on the model of
 * EInvoicingCorrections): the student's employees - read in their dossier at its « Rendu » point, else as it stands -
 * against the levels, trial periods, notices and indemnities the answer key recorded, by PayrollComparator. The
 * payslips' lines are corrected by the payroll's entries, like every entry. Nothing when the answer key carries none of
 * these points, nor for a mission played on Sage. Part of the answer key's home: only the teacher's correction screen
 * calls it, through MissionCorrections.
 */
final readonly class PayrollCorrections
{
    public function __construct(
        private MissionAnswerKeyRepository $answerKeys,
        private MissionProgressRepository $progress,
        private EmployeeFacts $facts,
        private DossierContext $context,
    ) {
    }

    public function compare(MissionAssignment $assignment, Dossier $dossier): ?PayrollComparison
    {
        if ($assignment->getMission()->isOnSage()) {
            return null;
        }
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        $expected = null !== $answerKey && $answerKey->isRecorded() ? $answerKey->getPayroll() : null;
        if (null === $expected || [] === $expected) {
            return null;
        }
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        $source = null !== $point && $point->isReady() ? $point->getSnapshot() : $dossier;

        return PayrollComparator::compare($expected, $this->context->within($source, fn (): array => $this->facts->of($source)));
    }
}
