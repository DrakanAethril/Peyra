<?php

declare(strict_types=1);

namespace App\Entity\Connector;

use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorAccess;
use App\Repository\Connector\ConnectorSettingsRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The setting of Paramètres › Administration › Connecteur Claude: one row at most, written the first
 * time an administrator changes it. No row reads ConnectorAccess::DEFAULT.
 */
#[ORM\Entity(repositoryClass: ConnectorSettingsRepository::class)]
#[ORM\Table(name: 'connector_settings')]
class ConnectorSettings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: ConnectorAccess::class)]
    private ConnectorAccess $access;

    #[ORM\Column]
    private \DateTimeImmutable $changedAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $changedBy;

    public function __construct(ConnectorAccess $access, User $changedBy, \DateTimeImmutable $changedAt)
    {
        $this->access = $access;
        $this->changedBy = $changedBy;
        $this->changedAt = $changedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccess(): ConnectorAccess
    {
        return $this->access;
    }

    public function change(ConnectorAccess $access, User $by, \DateTimeImmutable $at): void
    {
        $this->access = $access;
        $this->changedBy = $by;
        $this->changedAt = $at;
    }

    public function getChangedAt(): \DateTimeImmutable
    {
        return $this->changedAt;
    }

    public function getChangedBy(): User
    {
        return $this->changedBy;
    }
}
