<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Enum\EInvoicing\EReportingStatus;
use App\Service\EInvoicing\EReporting\EReportingCodes;
use PHPUnit\Framework\TestCase;

/**
 * config/einvoicing/ereporting.yaml and EReportingStatus say the same thing (step 6.3h): 300 and 301, the
 * motives of a rejection EReportingControls finds, the categories the transactions carry.
 */
final class EReportingCodesTest extends TestCase
{
    private const string FILE = __DIR__.'/../../../../config/einvoicing/ereporting.yaml';

    public function testTheFileReadsWholeAndIsTheEnum(): void
    {
        $codes = new EReportingCodes(self::FILE);
        $codes->check();

        self::assertSame(array_map(static fn (EReportingStatus $status): int => $status->value, EReportingStatus::cases()), array_keys($codes->statuses()));
        foreach (EReportingStatus::cases() as $status) {
            self::assertSame($status->label(), $codes->statuses()[$status->value]['label']);
            self::assertNotSame('', $codes->definition($status));
        }
        self::assertSame(['REJ_SEMAN', 'REJ_UNI', 'REJ_COH', 'REJ_PER'], array_keys($codes->rejectionReasons()));
        self::assertSame(['TLB1', 'TPS1', 'TNT1', 'TMA1'], array_keys($codes->b2cCategories()));
        self::assertSame(['LB', 'PS', 'LBPS'], array_keys($codes->internationalCategories()));
    }
}
