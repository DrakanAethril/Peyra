<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\AnalyticAxisRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * An analytic axis of the dossier (« CENTRES », « FAMILLES », « AFFAIRES »): a line of charges or
 * products is shared out on each axis independently, at most 100 % per axis (lot 5, step 5.1).
 * AnalyticStructure is the one writer.
 */
#[ORM\Entity(repositoryClass: AnalyticAxisRepository::class)]
#[ORM\Table(name: 'analytic_axis')]
#[ORM\UniqueConstraint(name: 'uniq_analytic_axis_dossier_code', columns: ['dossier_id', 'code'])]
class AnalyticAxis implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Capitals, digits and « _ », 1 to 20; never changes once created. */
    #[ORM\Column(length: 20)]
    private string $code;

    #[ORM\Column(length: 80)]
    private string $label;

    public function __construct(Dossier $dossier, string $code, string $label)
    {
        $this->dossier = $dossier;
        $this->code = $code;
        $this->label = $label;
    }

    public function getId(): ?int
    {
        return $this->id;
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
