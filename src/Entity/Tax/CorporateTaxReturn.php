<?php

declare(strict_types=1);

namespace App\Entity\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Dossier\Exercise;
use App\Repository\Tax\CorporateTaxReturnRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The corporate tax of an exercise (Fiscalité › Impôt sur les sociétés, step 3.7a): what the person
 * states and types only - the 2058-A and 2058-C lines they enter (whole euros and a justification, by
 * case), the deficits carried from the previous exercise when no return of it says them, whether the
 * capital meets the SMEs' condition, the taxes of reference of the instalments. The fiscal result, the
 * tax, the instalments and the balance are worked out again at each display; what was paid is read
 * from the books by its pièce. One row per dossier and exercise. The tax return (step 3.7b) keeps here,
 * the same way, only the cases of the 2050 to 2053 and of the 2065 the person typed, with their
 * justification: the rest is fed from the books at each display.
 */
#[ORM\Entity(repositoryClass: CorporateTaxReturnRepository::class)]
#[ORM\Table(name: 'corporate_tax_return')]
#[ORM\UniqueConstraint(name: 'uniq_corporate_tax_return', columns: ['dossier_id', 'exercise_id'])]
class CorporateTaxReturn implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Exercise $exercise;

    /** @var array<string, array{amount: int, note: string}> case => whole euros and justification */
    #[ORM\Column(name: 'entered_lines', type: Types::JSON)]
    private array $lines = [];

    /** @var array<string, array{amount: int, note: string}> case of the tax return => whole euros and justification */
    #[ORM\Column(type: Types::JSON)]
    private array $liasseLines = [];

    /** The deficits still to carry from the previous exercise (2058-B, K4), in whole euros; null: none stated. */
    #[ORM\Column(nullable: true)]
    private ?int $carriedForward = null;

    /** The capital is fully paid up and held at 75 % at least by natural persons (the SMEs' reduced rate). */
    #[ORM\Column]
    private bool $smeCapital = true;

    /** The corporate tax of the last exercise closed, in whole euros, when the dossier holds no return of it. */
    #[ORM\Column(nullable: true)]
    private ?int $referenceTax = null;

    /** The corporate tax of the exercise before it, for the first instalment; null: the last one serves. */
    #[ORM\Column(nullable: true)]
    private ?int $referenceTaxBefore = null;

    public function __construct(Dossier $dossier, Exercise $exercise)
    {
        $this->dossier = $dossier;
        $this->exercise = $exercise;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExercise(): Exercise
    {
        return $this->exercise;
    }

    /** @return array<string, array{amount: int, note: string}> */
    public function getLines(): array
    {
        return $this->lines;
    }

    /** @param array<string, array{amount: int, note: string}> $lines the cases to set; the others are kept */
    public function recordLines(array $lines): void
    {
        foreach ($lines as $code => $line) {
            if (0 === $line['amount'] && '' === $line['note']) {
                unset($this->lines[$code]);
            } else {
                $this->lines[$code] = $line;
            }
        }
        ksort($this->lines);
    }

    /** @return array<string, array{amount: int, note: string}> */
    public function getLiasseLines(): array
    {
        return $this->liasseLines;
    }

    /**
     * @param array<string, array{amount: int, note: string}|null> $lines the cases to set; null drops one; the others are kept
     */
    public function recordLiasseLines(array $lines): void
    {
        foreach ($lines as $code => $line) {
            if (null === $line) {
                unset($this->liasseLines[$code]);
            } else {
                $this->liasseLines[$code] = $line;
            }
        }
        ksort($this->liasseLines);
    }

    public function getCarriedForward(): ?int
    {
        return $this->carriedForward;
    }

    public function setCarriedForward(?int $carriedForward): void
    {
        $this->carriedForward = $carriedForward;
    }

    public function hasSmeCapital(): bool
    {
        return $this->smeCapital;
    }

    public function setSmeCapital(bool $smeCapital): void
    {
        $this->smeCapital = $smeCapital;
    }

    public function getReferenceTax(): ?int
    {
        return $this->referenceTax;
    }

    public function getReferenceTaxBefore(): ?int
    {
        return $this->referenceTaxBefore;
    }

    public function setReferences(?int $referenceTax, ?int $referenceTaxBefore): void
    {
        $this->referenceTax = $referenceTax;
        $this->referenceTaxBefore = $referenceTaxBefore;
    }
}
