<?php

declare(strict_types=1);

namespace App\Entity\Finance;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Finance\FinancialAnalysisRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The financial analysis of a dossier (Pilotage › Analyse financière, lot 5, step 5.4): one per dossier,
 * made at its first save, keeping only what the books do not say - nothing calculated is stored: the
 * tables are worked out again at each display from the financial statements (step 3.6).
 *
 * - `retreatments`: in cents by field (Retreatments) - `externalStaff` and `leasePayments` null when
 *   left to what the books propose (accounts 621 and 612), the others zero when not typed;
 * - `answers`: at « Aucun filet », the figures the student typed, by cell, in cents or hundredths;
 * - `comments`: the student's structured comment (step 5.4b), a text by rubric (AnalysisCommentRubric),
 *   null until first written.
 */
#[ORM\Entity(repositoryClass: FinancialAnalysisRepository::class)]
#[ORM\Table(name: 'financial_analysis')]
#[ORM\UniqueConstraint(name: 'uniq_financial_analysis_dossier', columns: ['dossier_id'])]
class FinancialAnalysis implements DossierOwned
{
    use DossierOwnedTrait;

    public const array FIELDS = ['externalStaff', 'leasePayments', 'leaseDepreciation', 'leaseOrigin', 'leaseAccumulated', 'discountedBills'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** @var array<string, int|null> */
    #[ORM\Column(type: Types::JSON)]
    private array $retreatments = [];

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers = [];

    /** @var array<string, string>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $comments = null;

    public function __construct(Dossier $dossier)
    {
        $this->dossier = $dossier;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** @return array<string, int|null> */
    public function getRetreatments(): array
    {
        return $this->retreatments;
    }

    /** @param array<string, int|null> $retreatments */
    public function setRetreatments(array $retreatments): void
    {
        $this->retreatments = $retreatments;
    }

    /** @return array<string, int> */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    /** @param array<string, int> $answers */
    public function setAnswers(array $answers): void
    {
        $this->answers = $answers;
    }

    /** @return array<string, string> by AnalysisCommentRubric value */
    public function getComments(): array
    {
        return $this->comments ?? [];
    }

    /** @param array<string, string> $comments */
    public function setComments(array $comments): void
    {
        $this->comments = $comments;
    }
}
