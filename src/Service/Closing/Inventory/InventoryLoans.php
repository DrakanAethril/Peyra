<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Enum\Closing\InventoryWorkKind;
use App\Repository\Closing\InventoryWorkRepository;
use App\Service\Closing\Inventory\Assistant\LoansAssistant;
use App\Service\Shared\Money;

/**
 * The loans of the inventory work as the annexe reads them (steps 3.5 and 3.6): the capital owed on a
 * day that falls due within the next twelve months, by loan account - what the maturities table moves
 * from « à plus d'un an » to « à un an au plus ». The loans are the exercise's inventory's, or the
 * latest earlier one's (they carry over).
 */
final readonly class InventoryLoans
{
    public function __construct(private InventoryWorkRepository $works)
    {
    }

    /** @return array<array-key, Money> by account number */
    public function dueWithinYear(Dossier $dossier, Exercise $exercise, \DateTimeImmutable $at): array
    {
        $work = $this->works->findLatestUpTo($dossier, InventoryWorkKind::Loans, $exercise->getStartsOn());
        $due = [];
        foreach (LoansAssistant::positions(null === $work ? [] : $work->getLines(), $at) as [$line, , $position]) {
            $account = LineValue::text($line, 'account');
            $due[$account] = ($due[$account] ?? Money::zero())->plus($position->withinYear);
        }

        return $due;
    }
}
