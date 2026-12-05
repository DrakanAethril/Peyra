<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Mission\SageDeposit;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The Sage deposits a request received or sent back, made once its answer is sent
 * (App\EventListener\SageDepositWorkListener, on kernel.terminate): the depositor reads the verdict
 * at once. What a stopped worker leaves, app:sage-deposits:advance makes.
 */
final class SageDepositQueue implements ResetInterface
{
    /** @var list<int> */
    private array $deposits = [];

    public function add(SageDeposit $deposit): void
    {
        $id = $deposit->getId() ?? throw new \LogicException('A saved deposit is queued.');
        if (!\in_array($id, $this->deposits, true)) {
            $this->deposits[] = $id;
        }
    }

    /** @return list<int> what was asked, emptied */
    public function take(): array
    {
        $taken = $this->deposits;
        $this->reset();

        return $taken;
    }

    public function reset(): void
    {
        $this->deposits = [];
    }
}
