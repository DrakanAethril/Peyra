<?php

declare(strict_types=1);

namespace App\Service\Regulatory;

use App\Entity\Dossier\Dossier;

/**
 * The regulatory values as one dossier reads them (RegulatoryReader::of()). A dossier may carry the day its values were noted
 * down (Dossier::getRegulatoryAsOf(), step 9D.5b): for the days after it, up to the end of that calendar year, a value of the
 * files that takes effect after it is not read, so that a company whose missions and answer keys are written keeps its amounts in
 * every copy. An administrator's value is always read, and so is everything from the 1st of January that follows.
 */
final readonly class DossierRegulatory
{
    public function __construct(private RegulatoryReader $reader, private Dossier $dossier)
    {
    }

    public function at(\DateTimeImmutable $day): RegulatorySnapshot
    {
        return $this->reader->read($day, $this->dossier->keepsNotedRegulatoryValuesOn($day) ? $this->dossier->getRegulatoryAsOf() : null);
    }
}
