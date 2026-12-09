<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Mission\Mission;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The missions `mission_create` or `mission_update` wrote in a request, whose answer key is played once its answer is sent
 * (App\EventListener\BuiltMissionPlayListener, on kernel.terminate): the connector is answered at once. What a stopped
 * worker leaves, app:dossier-build:advance plays.
 */
final class BuiltMissionQueue implements ResetInterface
{
    /** @var list<int> */
    private array $missions = [];

    public function add(Mission $mission): void
    {
        $id = $mission->getId() ?? throw new \LogicException('A saved mission is queued.');
        if (!\in_array($id, $this->missions, true)) {
            $this->missions[] = $id;
        }
    }

    /** @return list<int> what was asked, emptied */
    public function take(): array
    {
        $taken = $this->missions;
        $this->reset();

        return $taken;
    }

    public function reset(): void
    {
        $this->missions = [];
    }
}
