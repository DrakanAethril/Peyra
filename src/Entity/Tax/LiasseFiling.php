<?php

declare(strict_types=1);

namespace App\Entity\Tax;

use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Dossier\Exercise;
use App\Repository\Tax\LiasseFilingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A tax return (liasse 2065, 2050 to 2053, 2058-A to C) the simulated tax portal accepted (step 3.7b):
 * the acknowledgement's number, the dossier's date it was filed on, and what it declared - every case
 * in whole euros, the 2065's frame C and the 2058's included, with the justifications -, frozen so that
 * the acknowledgement and the teacher's correction keep saying it. One per exercise; a rejected filing
 * leaves nothing. Liasses is the one writer.
 */
#[ORM\Entity(repositoryClass: LiasseFilingRepository::class)]
#[ORM\Table(name: 'liasse_filing')]
#[ORM\UniqueConstraint(name: 'uniq_liasse_filing_exercise', columns: ['dossier_id', 'exercise_id'])]
#[ORM\UniqueConstraint(name: 'uniq_liasse_filing_number', columns: ['dossier_id', 'number'])]
class LiasseFiling implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Exercise $exercise;

    /** The acknowledgement's number, « 2065-2027-000001 ». */
    #[ORM\Column(length: 20)]
    private string $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $filedOn;

    /** @var array<string, int> what was filed, case => whole euros (totals, the 2065's roles as « 2065-normal »… and the 2058's included) */
    #[ORM\Column(type: Types::JSON)]
    private array $declared;

    /** @var array<string, string> case => the justification of a case typed */
    #[ORM\Column(type: Types::JSON)]
    private array $notes;

    /**
     * @param array<string, int>    $declared
     * @param array<string, string> $notes
     */
    public function __construct(CorporateTaxReturn $return, string $number, \DateTimeImmutable $filedOn, array $declared, array $notes)
    {
        $this->dossier = $return->getDossier();
        $this->exercise = $return->getExercise();
        $this->number = $number;
        $this->filedOn = $filedOn;
        $this->declared = $declared;
        $this->notes = $notes;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExercise(): Exercise
    {
        return $this->exercise;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getFiledOn(): \DateTimeImmutable
    {
        return $this->filedOn;
    }

    /** @return array<string, int> */
    public function getDeclared(): array
    {
        return $this->declared;
    }

    /** @return array<string, string> */
    public function getNotes(): array
    {
        return $this->notes;
    }
}
