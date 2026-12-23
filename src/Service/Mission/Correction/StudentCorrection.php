<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Mission\PositioningLevel;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssessmentRepository;
use App\Service\Shared\Referential\Referential;

/**
 * What a student receives of the compared correction once the teacher published it (step 2.11b;
 * design-ux.md § 4.10 point 8): the positioning and the comment decided, and their own gaps in words -
 * never the answer key's entries, never another student's. Nothing before the publication: every
 * method answers null.
 *
 * @phpstan-type Received array{levels: list<array{code: string, title: string, level: PositioningLevel}>, comment: string}
 */
final readonly class StudentCorrection
{
    public function __construct(
        private MissionAssessmentRepository $assessments,
        private DossierCorrections $corrections,
        private MissionAnswerKeyRepository $answerKeys,
        private DistributionCopyRepository $copies,
        private Referential $referential,
    ) {
    }

    /** Whether the dossier is one of the distribution's and the correction is published. */
    public function isPublishedFor(MissionAssignment $assignment, Dossier $dossier): bool
    {
        if (!$assignment->isCorrectionPublished()) {
            return false;
        }
        foreach ($this->copies->findByDistribution($assignment->getDistribution()) as $copy) {
            if ($copy->getDossier()?->getId() === $dossier->getId()) {
                return true;
            }
        }

        return false;
    }

    /** @return Received|null the positioning and comment, once published (null when nothing was decided) */
    public function assessment(MissionAssignment $assignment, Dossier $dossier): ?array
    {
        if (!$assignment->isCorrectionPublished()) {
            return null;
        }
        $assessment = $this->assessments->findOneBy(['assignment' => $assignment, 'dossier' => $dossier]);
        if (null === $assessment) {
            return null;
        }
        $levels = [];
        foreach ($assessment->getLevels() as $code => $level) {
            $levels[] = ['code' => $code, 'title' => ($this->referential->activity($code)->title ?? $code), 'level' => $level];
        }

        return ['levels' => $levels, 'comment' => $assessment->getComment()];
    }

    /**
     * The student's gaps in words, and the counts that frame them; for a mission played on Sage
     * (step 8.7), the entries of their export the deposit set aside, each with its reason; `social`, whether the
     * mission's filings on the social portal are compared (step 13.5) - for the teacher alone, which the page says.
     *
     * @return array{gaps: list<string>, social: bool, conforming: int, expected: int, spotted: int, toFind: int, sage: bool, setAside: list<array{piece: string, label: string, message: string}>}|null
     */
    public function gaps(MissionAssignment $assignment, Dossier $dossier): ?array
    {
        if (!$this->isPublishedFor($assignment, $dossier)) {
            return null;
        }
        $comparison = $this->corrections->compare($assignment, $dossier);
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        if (null === $comparison || null === $answerKey) {
            return null;
        }
        $pieces = array_map(static fn (array $entry): string => $entry['document'], $answerKey->getEntries());

        return [
            'gaps' => array_column(MissionCorrections::gaps($comparison, $pieces), 'text'),
            'social' => null === $comparison->sageDeposit && [] !== ($answerKey->getSocialFilings() ?? []),
            'conforming' => $comparison->entries->conformingCount(),
            'expected' => $comparison->entries->expectedCount,
            'spotted' => $comparison->pieces->spotted(),
            'toFind' => $comparison->pieces->toFind(),
            'sage' => null !== $comparison->sageDeposit,
            'setAside' => array_map(static fn (array $aside): array => ['piece' => $aside['piece'], 'label' => $aside['label'], 'message' => $aside['message']], $comparison->sageDeposit?->getReport()['setAside'] ?? []),
        ];
    }
}
