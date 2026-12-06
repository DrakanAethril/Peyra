<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Identity\User;
use App\Repository\Mission\SageDepositBatchRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The files a teacher sent at once to deposit for a whole class (lot 8, step 8.6; conception § 15),
 * read and waiting for their confirmation: one batch per teacher and mission given, a new one
 * replacing the one not confirmed, deleted when confirmed or abandoned. Global, like the deposits it
 * becomes. Written by SageDepositBatches alone.
 *
 * Each file (`files`, JSON): `name`; `payload` (the bytes, gzip then base64); `entries` (the entries
 * read, null when refused); `refusal` (the sentence of the refusal, null when read); `guess` (the id
 * of the copy SageDepositBatchRules proposes, null for nobody).
 *
 * @phpstan-type BatchFile array{name: string, payload: string, entries: ?int, refusal: ?string, guess: ?int}
 */
#[ORM\Entity(repositoryClass: SageDepositBatchRepository::class)]
#[ORM\Table(name: 'sage_deposit_batch')]
#[ORM\UniqueConstraint(name: 'uniq_sage_deposit_batch', columns: ['assignment_id', 'created_by_id'])]
class SageDepositBatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MissionAssignment $assignment;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $createdBy;

    /** Real time. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var list<BatchFile> */
    #[ORM\Column(type: Types::JSON)]
    private array $files;

    /** @param list<BatchFile> $files */
    public function __construct(MissionAssignment $assignment, User $createdBy, \DateTimeImmutable $createdAt, array $files)
    {
        $this->assignment = $assignment;
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt;
        $this->files = $files;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAssignment(): MissionAssignment
    {
        return $this->assignment;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return list<BatchFile> */
    public function getFiles(): array
    {
        return $this->files;
    }

    /** The bytes of the file at this position, as they were sent. */
    public function bytesOf(int $index): string
    {
        $decoded = base64_decode($this->files[$index]['payload'], true);

        return false === $decoded ? '' : (string) gzdecode($decoded);
    }
}
