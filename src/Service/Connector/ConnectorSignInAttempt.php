<?php

declare(strict_types=1);

namespace App\Service\Connector;

use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorSignIn;

/** What ConnectorPasswords::check() made of a login and a connector password. */
final readonly class ConnectorSignInAttempt
{
    /** @param User|null $user set when the outcome is Accepted, and only then */
    public function __construct(public ConnectorSignIn $outcome, public ?User $user = null)
    {
    }

    /** @phpstan-assert-if-true !null $this->user */
    public function isAccepted(): bool
    {
        return ConnectorSignIn::Accepted === $this->outcome && null !== $this->user;
    }
}
