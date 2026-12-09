<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The constructions a request gave a chunk to, or looked at, whose passes run once its answer is sent
 * (App\EventListener\DossierBuildWorkListener, on kernel.terminate): the connector is answered at once. What a stopped
 * worker leaves, app:dossier-build:advance finishes.
 */
final class DossierBuildQueue implements ResetInterface
{
    /** @var list<int> */
    private array $builds = [];

    public function add(DossierBuild $build): void
    {
        $id = $build->getId() ?? throw new \LogicException('A saved construction is queued.');
        if (!\in_array($id, $this->builds, true)) {
            $this->builds[] = $id;
        }
    }

    /** @return list<int> what was asked, emptied */
    public function take(): array
    {
        $taken = $this->builds;
        $this->reset();

        return $taken;
    }

    public function reset(): void
    {
        $this->builds = [];
    }
}
