<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssessment;
use App\Enum\Mission\PositioningLevel;

/**
 * One copy of the compared correction (step 2.11b): its dossier and holder, its comparison (null
 * without an answer key), the level the tool proposes, what the teacher decided, and its gaps in
 * words, each with the signature that makes two students' gaps the same error. Its electronic
 * invoicing compared (step 6.3j2, null when the answer key expects nothing there) weighs on the
 * activities of P1 and P3 the mission aims at: their level is proposed apart (`proposals`). Its payroll compared (step
 * 9A.12, null when the answer key carries no level, trial period, notice nor indemnity) adds its gaps to the others and
 * weighs on the activities of P4 (review 9A.R1), proposed apart too; so do its social filings (step 13.5, null when the
 * answer key expects none).
 */
final readonly class CorrectionCopy
{
    /**
     * @param list<array{signature: string, text: string}> $gaps
     * @param array<string, ?PositioningLevel>            $proposals by activity code, where it differs from `proposal`
     */
    public function __construct(
        public Dossier $dossier,
        public string $name,
        public ?DossierComparison $comparison,
        public ?PositioningLevel $proposal,
        public ?MissionAssessment $assessment,
        public array $gaps,
        public ?EInvoicingComparison $einvoicing = null,
        public array $proposals = [],
        public ?PayrollComparison $payroll = null,
        public ?SocialFilingComparison $social = null,
    ) {
    }

    /** The level the tool proposes for one activity of the mission. */
    public function proposalFor(string $code): ?PositioningLevel
    {
        return \array_key_exists($code, $this->proposals) ? $this->proposals[$code] : $this->proposal;
    }

    /** The level the list of copies shows: the lowest of the general proposal and of each activity's (review 9A.R2). */
    public function listedProposal(): ?PositioningLevel
    {
        return PositioningProposal::lowest([$this->proposal, ...array_values($this->proposals)]);
    }

    public function gapCount(): int
    {
        return \count($this->gaps);
    }
}
