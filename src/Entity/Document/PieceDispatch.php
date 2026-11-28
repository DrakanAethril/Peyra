<?php

declare(strict_types=1);

namespace App\Entity\Document;

use App\Entity\Dossier\Distribution;
use App\Entity\Identity\User;
use App\Repository\Document\PieceDispatchRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An « unforeseen » pièce sent to a whole class during a mission (step 2.10; design-ux.md § 4.10,
 * « Envoyer une pièce »): a pièce of the distribution's template, copied into each of its dossiers,
 * one dossier per pass in the background (PieceDispatches). Global: it spans dossiers. The source is
 * named by its id in the template (no key: the template's content may be erased by a return), and by
 * its label for the page. `pending` lists the dossiers still to receive it; `failures` the ones that
 * could not, with why. The moment it was sent is real time (audit).
 */
#[ORM\Entity(repositoryClass: PieceDispatchRepository::class)]
#[ORM\Table(name: 'piece_dispatch')]
class PieceDispatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Distribution $distribution;

    #[ORM\Column]
    private int $sourceDocumentId;

    #[ORM\Column(length: 255)]
    private string $label;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $sentBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $sentAt;

    /** @var list<int> the dossiers still to receive it */
    #[ORM\Column(type: Types::JSON)]
    private array $pending;

    #[ORM\Column]
    private int $delivered = 0;

    /** The dossiers that already held that pièce (same nature, number, third party and total). */
    #[ORM\Column]
    private int $skipped = 0;

    /** @var list<array{dossier: int, reason: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $failures = [];

    /** @param list<int> $dossierIds */
    public function __construct(Distribution $distribution, int $sourceDocumentId, string $label, User $sentBy, \DateTimeImmutable $sentAt, array $dossierIds)
    {
        $this->distribution = $distribution;
        $this->sourceDocumentId = $sourceDocumentId;
        $this->label = mb_substr($label, 0, 255);
        $this->sentBy = $sentBy;
        $this->sentAt = $sentAt;
        $this->pending = $dossierIds;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDistribution(): Distribution
    {
        return $this->distribution;
    }

    public function getSourceDocumentId(): int
    {
        return $this->sourceDocumentId;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getSentBy(): User
    {
        return $this->sentBy;
    }

    public function getSentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }

    /** @return list<int> */
    public function getPending(): array
    {
        return $this->pending;
    }

    public function isRunning(): bool
    {
        return [] !== $this->pending;
    }

    public function getDelivered(): int
    {
        return $this->delivered;
    }

    public function getSkipped(): int
    {
        return $this->skipped;
    }

    /** @return list<array{dossier: int, reason: string}> */
    public function getFailures(): array
    {
        return $this->failures;
    }

    /** One dossier done: it received the pièce, already held it, or could not (and why). */
    public function settle(int $dossierId, PieceDispatchOutcome $outcome, ?string $reason = null): void
    {
        $this->pending = array_values(array_diff($this->pending, [$dossierId]));
        match ($outcome) {
            PieceDispatchOutcome::Delivered => ++$this->delivered,
            PieceDispatchOutcome::Skipped => ++$this->skipped,
            PieceDispatchOutcome::Failed => $this->failures[] = ['dossier' => $dossierId, 'reason' => (string) $reason],
        };
    }
}
