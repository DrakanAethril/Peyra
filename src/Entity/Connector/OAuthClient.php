<?php

declare(strict_types=1);

namespace App\Entity\Connector;

use App\Repository\Connector\OAuthClientRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An OAuth client of the Claude connector - in practice one claude.ai or Claude Code installation,
 * registered by itself through dynamic client registration (RFC 7591,
 * App\Controller\Connector\OAuthRegistrationController).
 *
 * **Public, never confidential.** It holds no secret: what proves it is PKCE on every authorisation
 * and a redirect URI drawn from a closed list (App\Service\Connector\OAuth\RedirectUriPolicy).
 * Registering is open to anyone on the internet by design, which is why a client, on its own,
 * opens nothing: only a teacher's consent turns one into an OAuthGrant.
 */
#[ORM\Entity(repositoryClass: OAuthClientRepository::class)]
#[ORM\Table(name: 'oauth_client')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_client_client_id', columns: ['client_id'])]
class OAuthClient
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $clientId;

    /** What the consent screen names, as the client declared it: displayed escaped, never trusted. */
    #[ORM\Column(length: 200)]
    private string $clientName;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $redirectUris;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $createdIp;

    /** @param list<string> $redirectUris */
    public function __construct(string $clientId, string $clientName, array $redirectUris, ?string $createdIp, \DateTimeImmutable $createdAt)
    {
        $this->clientId = $clientId;
        $this->clientName = $clientName;
        $this->redirectUris = $redirectUris;
        $this->createdIp = $createdIp;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    /** @return list<string> */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedIp(): ?string
    {
        return $this->createdIp;
    }
}
