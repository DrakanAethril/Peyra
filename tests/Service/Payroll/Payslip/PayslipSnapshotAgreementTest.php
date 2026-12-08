<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Payslip;

use App\Service\Payroll\Payslip\PayslipSnapshot;
use PHPUnit\Framework\TestCase;

/** Review 9A.R2: the agreement frozen with a payslip is what the paper prints; none is read as none. */
final class PayslipSnapshotAgreementTest extends TestCase
{
    public function testTheFrozenAgreementIsRead(): void
    {
        self::assertSame('Menuiseries (IDCC 3222)', PayslipSnapshot::agreementOf(['agreement' => 'Menuiseries (IDCC 3222)']));
    }

    public function testNoAgreementOrAnOldSnapshotReadsNone(): void
    {
        self::assertNull(PayslipSnapshot::agreementOf(['agreement' => null]));
        self::assertNull(PayslipSnapshot::agreementOf([]));
    }
}
