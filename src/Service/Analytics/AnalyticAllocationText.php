<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Accounting\EntryLine;
use App\Entity\Analytics\AnalyticAllocation;

/** A line's ventilation written back as the Analytique cell reads it (« ATELIER:80 ADMINISTRATION:20 »). */
final class AnalyticAllocationText
{
    public static function of(EntryLine $line): string
    {
        return AnalyticSpec::write(array_map(
            static fn (AnalyticAllocation $allocation): AnalyticShare => new AnalyticShare($allocation->getSection()->getCode(), $allocation->getSection()->getAxis()->getCode(), $allocation->getRate()),
            $line->getAllocations(),
        ));
    }
}
