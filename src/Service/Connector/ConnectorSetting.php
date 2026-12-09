<?php

declare(strict_types=1);

namespace App\Service\Connector;

use App\Entity\Connector\ConnectorSettings;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorAccess;
use App\Enum\Identity\AdministrationAction;
use App\Repository\Connector\ConnectorSettingsRepository;
use App\Service\Identity\AdministrationJournal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Who may use the Claude connector: the setting of Paramètres › Administration › Connecteur Claude
 * (conception § 17.7.1), Peyra's stand-in for Formatool's feature switch. Read at the consent and,
 * from step 10.12, at every call of the connector: closing it stops the connections in place
 * without revoking them.
 */
final readonly class ConnectorSetting
{
    public function __construct(
        private ConnectorSettingsRepository $settings,
        private AdministrationJournal $journal,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function current(): ConnectorAccess
    {
        return $this->settings->findCurrent()?->getAccess() ?? ConnectorAccess::DEFAULT;
    }

    /** The row behind the setting - who changed it last, and when - or null before the first change. */
    public function row(): ?ConnectorSettings
    {
        return $this->settings->findCurrent();
    }

    public function opensTo(User $user): bool
    {
        return $this->current()->opensTo($user->isTeacher(), $user->isAdministrator());
    }

    /** @return bool whether anything changed - the caller flushes */
    public function change(ConnectorAccess $access, User $administrator, \DateTimeImmutable $now): bool
    {
        $row = $this->settings->findCurrent();
        $before = $row?->getAccess() ?? ConnectorAccess::DEFAULT;
        if ($before === $access) {
            return false;
        }
        if (null === $row) {
            $this->entityManager->persist(new ConnectorSettings($access, $administrator, $now));
        } else {
            $row->change($access, $administrator, $now);
        }
        $this->journal->record($now, $administrator, AdministrationAction::ConnectorAccessChanged, 'Connecteur Claude', 'Connecteur Claude', $before->label().' → '.$access->label());

        return true;
    }
}
