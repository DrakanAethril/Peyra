<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EInvoicingFacts;

/**
 * The electronic invoicing of a mission corrected by comparison (lot 6, step 6.3j2, on the model of
 * LiasseCorrections): what the student did on the simulated platform - read in their dossier at its « Rendu »
 * point, else as it stands, what the copy held when it was made left out like the answer key's - against what the
 * answer key recorded, by EInvoicingComparator. Nothing when the answer key expects nothing there (none deposited,
 * answered nor filed), nor for a mission played on Sage. Part of the answer key's home: only the teacher's
 * correction screen calls it, through MissionCorrections.
 */
final readonly class EInvoicingCorrections
{
    public function __construct(
        private MissionAnswerKeyRepository $answerKeys,
        private MissionProgressRepository $progress,
        private EInvoicingFacts $facts,
        private DossierContext $context,
    ) {
    }

    public function compare(MissionAssignment $assignment, Dossier $dossier): ?EInvoicingComparison
    {
        if ($assignment->getMission()->isOnSage()) {
            return null;
        }
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        if (null === $answerKey || !$answerKey->isRecorded()) {
            return null;
        }
        $expected = $answerKey->getEInvoicing();
        if (null === $expected || !self::expects($expected)) {
            return null;
        }
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        $source = null !== $point && $point->isReady() ? $point->getSnapshot() : $dossier;
        $submitted = $this->context->within($source, fn (): array => $this->facts->of($source));

        return EInvoicingComparator::compare($expected, EInvoicingFacts::outside($submitted, $answerKey->getEInvoicingBaseline()));
    }

    /**
     * Whether the answer key expects anything on the platform: an invoice deposited, a received one answered, a
     * period filed, an invoice cancelled, completed or collected.
     *
     * @param array{issued: list<mixed>, received: list<array{answer: ?int, ...}>, filings: list<mixed>, cancelled?: list<mixed>, completed?: list<mixed>, collected?: list<mixed>} $expected
     */
    public static function expects(array $expected): bool
    {
        return [] !== $expected['issued'] || [] !== $expected['filings'] || [] !== ($expected['cancelled'] ?? []) || [] !== ($expected['completed'] ?? []) || [] !== ($expected['collected'] ?? []) || [] !== array_filter($expected['received'], static fn (array $one): bool => null !== $one['answer']);
    }
}
