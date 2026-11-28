<?php

declare(strict_types=1);

namespace App\Enum\Analytics;

/**
 * What a sales forecast's seasonal coefficients are worked out against (lot 5, step 5.3): each
 * observation divided by the trend of the least-squares line (« rapports à la tendance »), or by
 * its centred moving average (« rapports aux moyennes mobiles »).
 */
enum ForecastBasis: string
{
    case Trend = 'trend';
    case MovingAverage = 'moving';

    public function label(): string
    {
        return match ($this) {
            self::Trend => 'Rapports à la tendance',
            self::MovingAverage => 'Rapports aux moyennes mobiles centrées',
        };
    }
}
