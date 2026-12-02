<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Exit;

use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Exit\LegalNotice;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\TestCase;

/**
 * The notice the law sets (L1234-1, Légifrance, read on 02/12/2026): one month from six months of seniority at the
 * notification, two months from two years; nothing for a serious misconduct, a resignation, under six months.
 */
final class LegalNoticeTest extends TestCase
{
    use StandardPlanFixture;

    public function testTheMonthsBySeniorityAtTheNotification(): void
    {
        $months = static fn (ExitReason $reason, string $notified, ?ExitGround $ground = null): ?int => LegalNotice::months($reason, $ground, new \DateTimeImmutable('2024-03-01'), new \DateTimeImmutable($notified), self::regulatoryOn('2026-06-30'));

        self::assertSame(
            [null, 1, 1, 2, 2, 2, null, null],
            [
                $months(ExitReason::PersonalDismissal, '2024-08-31'),
                $months(ExitReason::PersonalDismissal, '2024-09-01'),
                $months(ExitReason::EconomicDismissal, '2026-02-28'),
                $months(ExitReason::PersonalDismissal, '2026-03-01'),
                $months(ExitReason::Retirement, '2026-06-01'),
                $months(ExitReason::MandatoryRetirement, '2026-06-01'),
                $months(ExitReason::PersonalDismissal, '2026-06-01', ExitGround::SeriousMisconduct),
                $months(ExitReason::Resignation, '2026-06-01'),
            ],
        );
        self::assertStringContainsString('2 mois (ancienneté de 2 ans 3 mois', (string) LegalNotice::proposal(ExitReason::PersonalDismissal, null, new \DateTimeImmutable('2024-03-01'), new \DateTimeImmutable('2026-06-01'), self::regulatoryOn('2026-06-30')));
    }
}
