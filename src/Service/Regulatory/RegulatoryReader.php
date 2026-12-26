<?php

declare(strict_types=1);

namespace App\Service\Regulatory;

use App\Entity\Dossier\Dossier;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Regulatory\RegulatoryOrigin;
use App\Repository\Regulatory\RegulatoryValueRepository;

/**
 * The one reading of the regulatory values by a calculation (README of the plan, § 8): the values
 * in force on a day - the dossier's date, never the server's. No rate is written in the code.
 *
 * Whatever concerns a dossier goes through of(): some keep the values noted down on a day (DossierRegulatory, step 9D.5b).
 * at() is the common reading, for what belongs to no dossier; RegulatoryDoorTest names the classes that may use it.
 */
final readonly class RegulatoryReader
{
    public function __construct(private RegulatoryValueRepository $values)
    {
    }

    public function of(Dossier $dossier): DossierRegulatory
    {
        return new DossierRegulatory($this, $dossier);
    }

    /**
     * What of($dossier)->at() reads for each dossier at its own date, in one query whatever the dossiers.
     *
     * @param list<Dossier> $dossiers
     *
     * @return array<int, RegulatorySnapshot> by dossier
     */
    public function onTheDatesOf(array $dossiers): array
    {
        if ([] === $dossiers) {
            return [];
        }
        $rows = $this->values->findEffectiveOn(max(array_map(static fn (Dossier $dossier): \DateTimeImmutable => $dossier->getDossierDate(), $dossiers)));
        $snapshots = [];
        foreach ($dossiers as $dossier) {
            $snapshots[(int) $dossier->getId()] = $this->of($dossier)->at($dossier->getDossierDate(), $rows);
        }

        return $snapshots;
    }

    public function at(\DateTimeImmutable $day): RegulatorySnapshot
    {
        return $this->read($day);
    }

    /**
     * @internal DossierRegulatory is the caller
     *
     * @param ?\DateTimeImmutable $notedOn the files' values that take effect after that day are left out, an administrator's never
     * @param list<string>        $without the keys left out whatever their day and their origin
     * @param ?list<RegulatoryValue> $rows  the rows already read, in reading order, at least up to that day; null to read them
     */
    public function read(\DateTimeImmutable $day, ?\DateTimeImmutable $notedOn = null, array $without = [], ?array $rows = null): RegulatorySnapshot
    {
        $inForce = [];
        $until = $day->format('Y-m-d');
        // In reading order: for each key, the last row taking effect by that day is the one in force.
        foreach ($rows ?? $this->values->findEffectiveOn($day) as $row) {
            if ($row->getEffectiveFrom()->format('Y-m-d') > $until) {
                continue;
            }
            if (null === $notedOn || RegulatoryOrigin::Administrator === $row->getOrigin() || $row->getEffectiveFrom()->format('Y-m-d') <= $notedOn->format('Y-m-d')) {
                $inForce[$row->getKey()] = $row;
            }
        }

        return new RegulatorySnapshot($day, array_diff_key($inForce, array_flip($without)));
    }
}
