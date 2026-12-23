<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Payslip;

use App\Service\Payroll\Payslip\PayslipEmployment;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use PHPUnit\Framework\TestCase;

/** Review 9A.R2: the agreement frozen with a payslip is what the paper prints; none is read as none. */
final class PayslipSnapshotAgreementTest extends TestCase
{
    public function testTheFrozenAgreementIsRead(): void
    {
        self::assertSame('Menuiseries (IDCC 3222)', PayslipSnapshot::agreementOf(['agreement' => 'Menuiseries (IDCC 3222)']));
    }

    public function testTheFrozenForfaitIsReadAndAnOlderPayslipHasNone(): void
    {
        self::assertSame('Forfait annuel en jours : 218 jours par an', PayslipSnapshot::forfaitOf(['forfait' => 'Forfait annuel en jours : 218 jours par an']));
        self::assertNull(PayslipSnapshot::forfaitOf(['forfait' => null]));
        self::assertNull(PayslipSnapshot::forfaitOf(['agreement' => null]));
    }

    public function testTheFrozenEmploymentIsReadAndAnOlderPayslipHasNone(): void
    {
        self::assertEquals(new PayslipEmployment('Comptable', 'Non-cadre', 'Niveau 3'), PayslipSnapshot::employmentOf(['employment' => ['jobTitle' => 'Comptable', 'statusLabel' => 'Non-cadre', 'classification' => 'Niveau 3']]));
        self::assertNull(PayslipSnapshot::employmentOf(['forfait' => null]));
        self::assertNull(PayslipSnapshot::employmentOf(['employment' => null]));
    }

    public function testNoAgreementOrAnOldSnapshotReadsNone(): void
    {
        self::assertNull(PayslipSnapshot::agreementOf(['agreement' => null]));
        self::assertNull(PayslipSnapshot::agreementOf([]));
    }
}
