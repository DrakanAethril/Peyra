<?php

declare(strict_types=1);

namespace App\Entity\Dossier;

use App\Entity\Identity\User;
use App\Enum\Dossier\TakeAwayState;
use App\Repository\Dossier\TakeAwayRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A person's archive of a dossier (« Emporter le dossier », lot 6, step 6.4a): one row per person and dossier,
 * holding two things apart - the last asking (its state, its token, its progress, why it failed) and the archive
 * they have (its file, its weight, when its data were read) -, so that the archive in hand stays downloadable until
 * the next one replaces it. Global, like a restore point: it is a person's, not the dossier's content; no copy
 * carries it, and it goes with the dossier or the account (its keys cascade, DossierEraser takes the files).
 *
 * The background work writes through TakeAwayRepository, each write guarded by the token of the asking it serves:
 * a request made meanwhile, or a dossier deleted, makes it write nothing.
 */
#[ORM\Entity(repositoryClass: TakeAwayRepository::class)]
#[ORM\Table(name: 'dossier_take_away')]
#[ORM\UniqueConstraint(name: 'uniq_dossier_take_away_person', columns: ['dossier_id', 'person_id'])]
#[ORM\Index(name: 'idx_dossier_take_away_state', columns: ['state', 'requested_at'])]
class TakeAway
{
    /** An asking whose work stopped this many times (a container killed in the middle) is a failure. */
    public const int ATTEMPTS = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Dossier $dossier;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $person;

    #[ORM\Column(length: 16, enumType: TakeAwayState::class)]
    private TakeAwayState $state = TakeAwayState::Waiting;

    /** Drawn at each asking: names its work directory and guards what its work writes. */
    #[ORM\Column(length: 32)]
    private string $token;

    #[ORM\Column]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column]
    private int $attempts = 0;

    /** The files made out of those to make, null until the dossier was read. */
    #[ORM\Column(nullable: true)]
    private ?int $filesDone = null;

    #[ORM\Column(nullable: true)]
    private ?int $filesTotal = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $failure = null;

    /** The archive in hand: null until a first one is ready. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $fileKey = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $fileSize = null;

    /** When its data were read, all at the same instant. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    /** The dossier's date then. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dossierDate = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $preparedAt = null;

    /** The PDFs its printing could not make: the archive's LISEZ-MOI names them. */
    #[ORM\Column(nullable: true)]
    private ?int $missingFiles = null;

    public function __construct(Dossier $dossier, User $person, \DateTimeImmutable $requestedAt)
    {
        $this->dossier = $dossier;
        $this->person = $person;
        $this->ask($requestedAt);
    }

    /** « Préparer l'archive », « Réessayer »: a new asking, the archive in hand kept. */
    public function ask(\DateTimeImmutable $at): void
    {
        $this->token = bin2hex(random_bytes(16));
        $this->state = TakeAwayState::Waiting;
        $this->requestedAt = $at;
        $this->attempts = 0;
        $this->filesDone = null;
        $this->filesTotal = null;
        $this->failure = null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDossier(): Dossier
    {
        return $this->dossier;
    }

    public function getPerson(): User
    {
        return $this->person;
    }

    public function getState(): TakeAwayState
    {
        return $this->state;
    }

    public function isPending(): bool
    {
        return \in_array($this->state, [TakeAwayState::Waiting, TakeAwayState::Preparing], true);
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getFilesDone(): ?int
    {
        return $this->filesDone;
    }

    public function getFilesTotal(): ?int
    {
        return $this->filesTotal;
    }

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function hasArchive(): bool
    {
        return null !== $this->fileKey;
    }

    public function getFileKey(): ?string
    {
        return $this->fileKey;
    }

    public function getFileSize(): ?int
    {
        return $this->fileSize;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function getDossierDate(): ?\DateTimeImmutable
    {
        return $this->dossierDate;
    }

    public function getPreparedAt(): ?\DateTimeImmutable
    {
        return $this->preparedAt;
    }

    public function getMissingFiles(): ?int
    {
        return $this->missingFiles;
    }
}
