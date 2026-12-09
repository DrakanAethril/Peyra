<?php

declare(strict_types=1);

namespace App\Service\Connector;

use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use App\Enum\Identity\AdministrationAction;
use App\Repository\Connector\OAuthGrantRepository;
use App\Service\Identity\AdministrationJournal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The connections a consent opened (OAuthGrant): granted, listed - the teacher's own in
 * « Connexions à Claude », everybody's in Administration › Connecteur Claude - and revoked. The
 * caller flushes.
 */
final readonly class ConnectorConnections
{
    public function __construct(
        private OAuthGrantRepository $grants,
        private AdministrationJournal $journal,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function grant(User $teacher, OAuthClient $client, string $scope, \DateTimeImmutable $now): OAuthGrant
    {
        $grant = new OAuthGrant($teacher, $client, $scope, $now);
        $this->entityManager->persist($grant);

        return $grant;
    }

    /** @return list<OAuthGrant> the connections still alive, most recently used first; everybody's when $teacher is null */
    public function live(\DateTimeImmutable $now, ?User $teacher = null): array
    {
        return $this->grants->findLive($now, $teacher);
    }

    /**
     * Closes a connection. An administrator closing somebody else's writes the administration
     * journal; a teacher closing their own writes nothing more than the revocation.
     */
    public function revoke(OAuthGrant $grant, User $by, \DateTimeImmutable $now): void
    {
        if ($grant->isRevoked()) {
            return;
        }
        $grant->revoke($now);
        $owner = $grant->getUser();
        if ($owner->getId() !== $by->getId()) {
            $this->journal->record($now, $by, AdministrationAction::ConnectorConnectionRevoked, $owner->getLogin(), $owner->getDisplayName(), $grant->getClient()->getClientName());
        }
    }
}
