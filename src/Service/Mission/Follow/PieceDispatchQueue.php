<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Document\PieceDispatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The pièces a request sent, or whose follow-up page asked again, served once its answer has left
 * (App\EventListener\PieceDispatchWorkListener). What a stopped worker leaves, app:distribution:advance
 * finishes.
 */
final class PieceDispatchQueue implements ResetInterface
{
    /** @var list<int> */
    private array $dispatches = [];

    public function add(PieceDispatch $dispatch): void
    {
        $id = $dispatch->getId() ?? throw new \LogicException('A saved dispatch is queued.');
        if (!\in_array($id, $this->dispatches, true)) {
            $this->dispatches[] = $id;
        }
    }

    /** @return list<int> what was asked, emptied */
    public function take(): array
    {
        $taken = $this->dispatches;
        $this->reset();

        return $taken;
    }

    public function reset(): void
    {
        $this->dispatches = [];
    }
}
