<?php

declare(strict_types=1);

namespace App\Entity\Analytics;

use App\Entity\Accounting\Account;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Enum\Analytics\AnalyticMovementKind;
use App\Repository\Analytics\AnalyticMovementRepository;
use App\Service\Shared\Money;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An analytic operation that exists in the analytic accounting only (lot 5, step 5.1): a
 * reventilation (charges of an account moved from a section to others, its lines summing to zero),
 * a charge supplétive or a difference of incorporation (charges added to or taken from the
 * sections). Its lines are charges, positive or negative. AnalyticMovements is the one writer; the
 * general accounting never sees it.
 */
#[ORM\Entity(repositoryClass: AnalyticMovementRepository::class)]
#[ORM\Table(name: 'analytic_movement')]
class AnalyticMovement implements DossierOwned
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 24, enumType: AnalyticMovementKind::class)]
    private AnalyticMovementKind $kind;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $movementDate;

    #[ORM\Column(length: 200)]
    private string $label;

    /** The charge account concerned: required for a reventilation, none for a charge supplétive. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?Account $account;

    /** @var Collection<int, AnalyticMovementLine> */
    #[ORM\OneToMany(targetEntity: AnalyticMovementLine::class, mappedBy: 'movement', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $lines;

    /** @param list<array{section: AnalyticSection, amount: Money}> $lines */
    public function __construct(Dossier $dossier, AnalyticMovementKind $kind, \DateTimeImmutable $date, string $label, ?Account $account, array $lines)
    {
        $this->dossier = $dossier;
        $this->kind = $kind;
        $this->movementDate = $date->setTime(0, 0);
        $this->label = $label;
        $this->account = $account;
        $this->lines = new ArrayCollection();
        foreach ($lines as $line) {
            $this->lines->add(new AnalyticMovementLine($this, $line['section'], $line['amount']));
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): AnalyticMovementKind
    {
        return $this->kind;
    }

    public function getMovementDate(): \DateTimeImmutable
    {
        return $this->movementDate;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getAccount(): ?Account
    {
        return $this->account;
    }

    /** @return list<AnalyticMovementLine> */
    public function getLines(): array
    {
        return array_values($this->lines->toArray());
    }

    public function total(): Money
    {
        return Money::sum(array_map(static fn (AnalyticMovementLine $line): Money => $line->getAmount(), $this->getLines()));
    }
}
