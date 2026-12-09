<?php

declare(strict_types=1);

namespace App\Entity\Connector;

use App\Entity\Identity\User;
use App\Repository\Connector\ConnectorPasswordRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The password a teacher chose for the Claude connector in « Connexions à Claude » (conception
 * § 17.7.8) - the one exception to « Peyra stores no password ». Only its hash is kept
 * (App\Service\Connector\ConnectorPasswords, hasher `connector`): it cannot be read back, only
 * replaced, and it opens the connector's consent screen and nothing else. One per teacher.
 */
#[ORM\Entity(repositoryClass: ConnectorPasswordRepository::class)]
#[ORM\Table(name: 'connector_password')]
#[ORM\UniqueConstraint(name: 'uniq_connector_password_user', columns: ['user_id'])]
class ConnectorPassword
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $user;

    #[ORM\Column(length: 255)]
    private string $passwordHash;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $changedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(User $user, string $passwordHash, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->passwordHash = $passwordHash;
        $this->createdAt = $now;
        $this->changedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function replace(string $passwordHash, \DateTimeImmutable $now): void
    {
        $this->passwordHash = $passwordHash;
        $this->changedAt = $now;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getChangedAt(): \DateTimeImmutable
    {
        return $this->changedAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function markUsed(\DateTimeImmutable $now): void
    {
        $this->lastUsedAt = $now;
    }
}
