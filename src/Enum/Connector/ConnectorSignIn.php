<?php

declare(strict_types=1);

namespace App\Enum\Connector;

/**
 * What App\Service\Connector\ConnectorPasswords::check() answers about a login and a password typed
 * on the consent screen. Refused and NoPassword read the same on screen: nobody learns which
 * accounts exist or have chosen a password.
 */
enum ConnectorSignIn
{
    case Accepted;
    case Refused;
    case NoPassword;
    /** The right connector password, which has since become the person's directory password. */
    case SameAsDirectoryPassword;
}
