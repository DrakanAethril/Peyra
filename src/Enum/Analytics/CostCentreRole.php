<?php

declare(strict_types=1);

namespace App\Enum\Analytics;

/**
 * What a centre of analysis is in a full-cost study (lot 5, step 5.2): an auxiliary centre gives
 * all its charges to other centres (the secondary distribution, reciprocal services included); a
 * principal centre keeps them and passes them to the costs through its unit of work, at the stage
 * its role names - the purchase cost, the production cost, the cost price.
 */
enum CostCentreRole: string
{
    case Auxiliary = 'auxiliary';
    case Supply = 'supply';
    case Production = 'production';
    case Distribution = 'distribution';

    public function label(): string
    {
        return match ($this) {
            self::Auxiliary => 'Auxiliaire',
            self::Supply => 'Principal · approvisionnement',
            self::Production => 'Principal · production',
            self::Distribution => 'Principal · distribution',
        };
    }

    public function isPrincipal(): bool
    {
        return self::Auxiliary !== $this;
    }

    /** The order of the distribution table's columns: auxiliaries, then supply, production, distribution. */
    public function rank(): int
    {
        return match ($this) {
            self::Auxiliary => 0,
            self::Supply => 1,
            self::Production => 2,
            self::Distribution => 3,
        };
    }
}
