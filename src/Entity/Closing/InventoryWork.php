<?php

declare(strict_types=1);

namespace App\Entity\Closing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Dossier\Exercise;
use App\Enum\Closing\InventoryWorkKind;
use App\Repository\Closing\InventoryWorkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A cycle of an exercise's inventory work (Immobilisations et clôture › Travaux d'inventaire, step
 * 3.5): its hypotheses only - the lines the person typed, as the cycle's assistant reads them
 * (InventoryRows: texts, cents, ISO days, decimal texts, booleans). What they come to and the entry
 * they ask for are worked out again at each display, and what was passed is read from the books by
 * the cycle's pièce. One row per dossier, exercise and cycle.
 */
#[ORM\Entity(repositoryClass: InventoryWorkRepository::class)]
#[ORM\Table(name: 'inventory_work')]
#[ORM\UniqueConstraint(name: 'uniq_inventory_work', columns: ['dossier_id', 'exercise_id', 'kind'])]
class InventoryWork implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Exercise $exercise;

    #[ORM\Column(length: 16, enumType: InventoryWorkKind::class)]
    private InventoryWorkKind $kind;

    /** @var list<array<string, string|int|bool>> */
    #[ORM\Column(name: 'hypotheses', type: Types::JSON)]
    private array $lines = [];

    public function __construct(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind)
    {
        $this->dossier = $dossier;
        $this->exercise = $exercise;
        $this->kind = $kind;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExercise(): Exercise
    {
        return $this->exercise;
    }

    public function getKind(): InventoryWorkKind
    {
        return $this->kind;
    }

    /** @return list<array<string, string|int|bool>> */
    public function getLines(): array
    {
        return $this->lines;
    }

    /** @param list<array<string, string|int|bool>> $lines */
    public function record(array $lines): void
    {
        $this->lines = $lines;
    }
}
