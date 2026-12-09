<?php

declare(strict_types=1);

namespace App\Entity\Connector;

use App\Entity\Identity\User;
use App\Repository\Connector\OAuthGrantRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One teacher's consent to one client - what « Connexions à Claude » lists as a connection, and
 * what « Révoquer » closes.
 *
 * Every code and every token hangs off a grant, so revoking it closes all of them at once, the
 * refresh token the client would otherwise keep renewing included. It is **revoked, never
 * deleted**: its number is how the audit trail names what was done through the connector
 * (« via Claude, connexion n° … »).
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
class OAuthGrant
{
    /**
     * How stale `lastUsedAt` may get before a call writes it again: the access token is checked on
     * every call of the connector, and a write per call would be a write per tool Claude runs.
     */
    public const int LAST_USED_RESOLUTION_SECONDS = 300;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OAuthClient $client;

    #[ORM\Column(length: 255)]
    private string $scope;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(User $user, OAuthClient $client, string $scope, \DateTimeImmutable $createdAt)
    {
        $this->user = $user;
        $this->client = $client;
        $this->scope = $scope;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    /** @return bool whether anything changed - the caller flushes only then */
    public function markUsed(\DateTimeImmutable $now): bool
    {
        if (null !== $this->lastUsedAt && $now->getTimestamp() - $this->lastUsedAt->getTimestamp() < self::LAST_USED_RESOLUTION_SECONDS) {
            return false;
        }
        $this->lastUsedAt = $now;

        return true;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function revoke(\DateTimeImmutable $now): void
    {
        $this->revokedAt ??= $now;
    }
}
