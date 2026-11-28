<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\AnalyticSectionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A section of an axis (a centre, a product, an affaire): « ATELIER » on CENTRES. Its code is
 * unique in the dossier, keys included (a ventilation names it alone), and never changes: the
 * ventilations by default and the keys are written with it (AnalyticSpec).
 */
#[ORM\Entity(repositoryClass: AnalyticSectionRepository::class)]
#[ORM\Table(name: 'analytic_section')]
#[ORM\UniqueConstraint(name: 'uniq_analytic_section_dossier_code', columns: ['dossier_id', 'code'])]
class AnalyticSection implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private AnalyticAxis $axis;

    #[ORM\Column(length: 20)]
    private string $code;

    #[ORM\Column(length: 80)]
    private string $label;

    public function __construct(Dossier $dossier, AnalyticAxis $axis, string $code, string $label)
    {
        $this->dossier = $dossier;
        $this->axis = $axis;
        $this->code = $code;
        $this->label = $label;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAxis(): AnalyticAxis
    {
        return $this->axis;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function rename(string $label): void
    {
        $this->label = $label;
    }
}
