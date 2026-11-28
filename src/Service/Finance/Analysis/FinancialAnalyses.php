<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Entity\Dossier\Dossier;
use App\Entity\Finance\FinancialAnalysis;
use App\Entity\Identity\User;
use App\Enum\Finance\AnalysisCommentRubric;
use App\Enum\Audit\AuditAction;
use App\Repository\Finance\FinancialAnalysisRepository;
use App\Service\Audit\AuditTrail;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the financial analysis (lot 5, step 5.4): save its retreatments - every field
 * checked, nothing saved while one is wrong - and the figures a student typed at « Aucun filet ». The
 * analysis is made at its first save, one per dossier. Each gesture goes to the dossier's trail.
 */
final readonly class FinancialAnalyses
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FinancialAnalysisRepository $analyses,
        private AuditTrail $auditTrail,
    ) {
    }

    /**
     * Amounts in cents, positive; `externalStaff` and `leasePayments` empty for what the books propose,
     * the others empty for zero. The accumulated depreciation of the lease does not exceed its value.
     *
     * @param array<string, string> $typed by FinancialAnalysis::FIELDS
     *
     * @return array<string, string> the errors, by field; empty when saved
     */
    public function saveRetreatments(Dossier $dossier, array $typed, User|string $actor): array
    {
        $errors = [];
        $saved = [];
        foreach (FinancialAnalysis::FIELDS as $field) {
            $value = trim($typed[$field] ?? '');
            if ('' === $value) {
                $saved[$field] = \in_array($field, ['externalStaff', 'leasePayments'], true) ? null : 0;
                continue;
            }
            if (1 !== preg_match('/^\d{1,15}$/', $value)) {
                $errors[$field] = 'Saisissez un montant positif ou nul.';
                continue;
            }
            $saved[$field] = (int) $value;
        }
        if (!isset($errors['leaseOrigin']) && !isset($errors['leaseAccumulated']) && ($saved['leaseAccumulated'] ?? 0) > ($saved['leaseOrigin'] ?? 0)) {
            $errors['leaseAccumulated'] = 'Les amortissements cumulés ne dépassent pas la valeur d’origine du bien.';
        }
        if ([] !== $errors) {
            return $errors;
        }
        $this->analysis($dossier)->setRetreatments($saved);
        $this->done($dossier, $actor, 'Retraitements de l’analyse financière enregistrés');

        return [];
    }

    /**
     * @param array<string, int|null> $answers by cell, null for a cell emptied
     * @param list<string>            $cells   the cells the analysis has: no other is kept
     */
    public function saveAnswers(Dossier $dossier, array $answers, array $cells, User|string $actor): void
    {
        $analysis = $this->analysis($dossier);
        $kept = [];
        foreach ($cells as $cell) {
            $value = \array_key_exists($cell, $answers) ? $answers[$cell] : ($analysis->getAnswers()[$cell] ?? null);
            if (null !== $value) {
                $kept[$cell] = $value;
            }
        }
        $analysis->setAnswers($kept);
        $this->done($dossier, $actor, 'Tableaux de l’analyse financière enregistrés');
    }

    /** The longest text a rubric of the comment keeps. */
    public const int COMMENT_LENGTH = 10000;

    /**
     * The student's comment, a text by rubric (an empty one is not kept).
     *
     * @param array<string, string> $typed by AnalysisCommentRubric value
     *
     * @return array<string, string> the errors, by rubric; empty when saved
     */
    public function saveComments(Dossier $dossier, array $typed, User|string $actor): array
    {
        $errors = [];
        $kept = [];
        foreach (AnalysisCommentRubric::cases() as $rubric) {
            $text = trim(str_replace("\r\n", "\n", $typed[$rubric->value] ?? ''));
            if (mb_strlen($text) > self::COMMENT_LENGTH) {
                $errors[$rubric->value] = 'Le texte dépasse '.number_format(self::COMMENT_LENGTH, 0, ',', "\u{202F}").' caractères.';
            } elseif ('' !== $text) {
                $kept[$rubric->value] = $text;
            }
        }
        if ([] !== $errors) {
            return $errors;
        }
        $this->analysis($dossier)->setComments($kept);
        $this->done($dossier, $actor, 'Commentaire de l’analyse financière enregistré');

        return [];
    }

    private function analysis(Dossier $dossier): FinancialAnalysis
    {
        $analysis = $this->analyses->findOf($dossier);
        if (null === $analysis) {
            $analysis = new FinancialAnalysis($dossier);
            $this->entityManager->persist($analysis);
        }

        return $analysis;
    }

    private function done(Dossier $dossier, User|string $actor, string $summary): void
    {
        $this->auditTrail->inDossier($dossier, AuditAction::FinancialAnalysisChanged, $actor, $summary, ['dossier' => $dossier->getId()]);
        $this->entityManager->flush();
    }
}
