<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Filing\SocialFilingFacts;

/**
 * The social filings of a mission corrected by comparison (lot 13, § 5.4, step 13.5, on the model of
 * EInvoicingCorrections): what the student filed on the simulated social portal - read in their dossier at its « Rendu »
 * point, else as it stands, what the copy held when it was made left out - against what the answer key recorded, by
 * SocialFilingComparator. Nothing when the answer key expects no filing - every one recorded before that step -, nor for
 * a mission played on Sage. Part of the answer key's home: only the teacher's correction screen calls it, through
 * MissionCorrections.
 */
final readonly class SocialFilingCorrections
{
    public function __construct(
        private MissionAnswerKeyRepository $answerKeys,
        private MissionProgressRepository $progress,
        private SocialFilingFacts $facts,
        private DossierContext $context,
    ) {
    }

    public function compare(MissionAssignment $assignment, Dossier $dossier): ?SocialFilingComparison
    {
        if ($assignment->getMission()->isOnSage()) {
            return null;
        }
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        $expected = null !== $answerKey && $answerKey->isRecorded() ? $answerKey->getSocialFilings() : null;
        if (null === $answerKey || null === $expected || [] === $expected) {
            return null;
        }
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        $source = null !== $point && $point->isReady() ? $point->getSnapshot() : $dossier;
        $submitted = $this->context->within($source, fn (): array => $this->facts->of($source));

        return SocialFilingComparator::compare($expected, SocialFilingFacts::outside($submitted, $answerKey->getSocialFilingBaseline()));
    }
}
