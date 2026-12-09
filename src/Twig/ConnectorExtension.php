<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Identity\User;
use App\Service\Connector\ConnectorSetting;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

/** The avatar menu's « Connexions à Claude » entry, drawn only for a teacher the connector is open to. */
final readonly class ConnectorExtension
{
    public function __construct(private ConnectorSetting $setting, private Security $security)
    {
    }

    #[AsTwigFunction('connector_open_to_me')]
    public function openToMe(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && !$this->security->isGranted('IS_IMPERSONATOR') && $this->setting->opensTo($user);
    }
}
