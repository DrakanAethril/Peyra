<?php

declare(strict_types=1);

namespace App\Service\Accounting\Fec\Deposit;

/** A door of the plan or the Ledger refused what a deposit would write (FecDepositWriter): nothing of it stays. */
final class FecDepositRefused extends \RuntimeException
{
}
