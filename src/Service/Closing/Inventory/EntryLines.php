<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Accounting\Entry\GridLine;
use App\Service\Shared\Money;

/**
 * The lines of an inventory entry as they are written (step 3.5), pure: an amount on its side, a
 * negative one on the other, a nil one makes no line; the lines stay one by one, as a student writes
 * them.
 */
final class EntryLines
{
    /** @var list<GridLine> */
    private array $lines = [];

    public function debit(string $account, Money $amount, string $thirdParty = ''): self
    {
        return $this->add($account, $thirdParty, $amount, true);
    }

    public function credit(string $account, Money $amount, string $thirdParty = ''): self
    {
        return $this->add($account, $thirdParty, $amount, false);
    }

    /** @return list<GridLine> */
    public function all(): array
    {
        return $this->lines;
    }

    private function add(string $account, string $thirdParty, Money $amount, bool $debit): self
    {
        if ($amount->isZero()) {
            return $this;
        }
        if ($amount->isNegative()) {
            $debit = !$debit;
            $amount = $amount->abs();
        }
        $this->lines[] = new GridLine($account, $thirdParty, '', $debit ? $amount->cents : 0, $debit ? 0 : $amount->cents);

        return $this;
    }
}
