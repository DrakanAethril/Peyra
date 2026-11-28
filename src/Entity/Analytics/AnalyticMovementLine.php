<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Service\Shared\Money;
use Doctrine\ORM\Mapping as ORM;

/** A section's charge in an analytic operation: positive adds charges to it, negative takes them away. */
#[ORM\Entity]
#[ORM\Table(name: 'analytic_movement_line')]
class AnalyticMovementLine implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AnalyticMovement $movement;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private AnalyticSection $section;

    #[ORM\Column(type: 'money')]
    private Money $amount;

    public function __construct(AnalyticMovement $movement, AnalyticSection $section, Money $amount)
    {
        $this->dossier = $movement->getDossier();
        $this->movement = $movement;
        $this->section = $section;
        $this->amount = $amount;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMovement(): AnalyticMovement
    {
        return $this->movement;
    }

    public function getSection(): AnalyticSection
    {
        return $this->section;
    }

    public function getAmount(): Money
    {
        return $this->amount;
    }
}
