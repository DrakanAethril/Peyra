<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Repository\Analytics\AnalyticKeyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A key of distribution (« clé de répartition »): a named share-out of one axis, written as a
 * ventilation (« ATELIER:80 BUREAU_ETUDES:5 ADMINISTRATION:15 », AnalyticSpec). Typed in the
 * grid's Analytique cell, it is expanded into its sections at that moment: a line keeps the rates
 * it was given, a key changed later moves no line.
 */
#[ORM\Entity(repositoryClass: AnalyticKeyRepository::class)]
#[ORM\Table(name: 'analytic_key')]
#[ORM\UniqueConstraint(name: 'uniq_analytic_key_dossier_code', columns: ['dossier_id', 'code'])]
class AnalyticKey implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $code;

    #[ORM\Column(length: 80)]
    private string $label;

    /** The share-out, sections of one axis only. */
    #[ORM\Column(length: 255)]
    private string $spec;

    public function __construct(Dossier $dossier, string $code, string $label, string $spec)
    {
        $this->dossier = $dossier;
        $this->code = $code;
        $this->label = $label;
        $this->spec = $spec;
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

    public function getSpec(): string
    {
        return $this->spec;
    }

    public function describe(string $label, string $spec): void
    {
        $this->label = $label;
        $this->spec = $spec;
    }
}
