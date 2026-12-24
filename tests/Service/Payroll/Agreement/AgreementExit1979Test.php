<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementNotice;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\AgreementTrialPeriod;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The trial period (art. 13, and L1221-19 to L1221-22) and the notice (art. 30 and 33) of IDCC 1979, step 9D.1. A notice in days
 * is said, never compared with the last day of the contract (step 9D.5).
 */
final class AgreementExit1979Test extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheTrialPeriodIsTheLawsAndLevelOneIsNotRenewed(): void
    {
        $clause = $this->terms()->trialPeriod() ?? throw new \LogicException('In force.');
        $fault = static fn (string $category, string $level, string $written): ?string => AgreementTrialPeriod::fault($clause, $category, 'Employés', $written, new \DateTimeImmutable('2026-09-07'), null, $level);

        self::assertSame('2 mois, renouvelable une fois (2 mois au plus), sauf au niveau I-1, non renouvelable', AgreementTrialPeriod::proposal($clause, 'employees'));
        self::assertSame(['3 mois, renouvelable une fois (3 mois au plus)', '4 mois, renouvelable une fois (4 mois au plus)'], [AgreementTrialPeriod::proposal($clause, 'supervisors'), AgreementTrialPeriod::proposal($clause, 'executives')]);
        self::assertSame([null, 2, 3, 4], [AgreementTrialPeriod::renewalMonths($clause, 'employees', null, 'I-1'), AgreementTrialPeriod::renewalMonths($clause, 'employees', null, 'I-2'), AgreementTrialPeriod::renewalMonths($clause, 'supervisors', null, 'IV-1'), AgreementTrialPeriod::renewalMonths($clause, 'executives', null, 'V-1')]);
        self::assertNull($fault('employees', 'I-1', '2 mois'));
        self::assertStringContainsString('à 2 mois, non renouvelable ;', (string) $fault('employees', 'I-1', '3 mois'));
        self::assertStringContainsString('à 2 mois, renouvelable une fois (2 mois au plus) ;', (string) $fault('employees', 'III-3', '3 mois'));
    }

    /** @return iterable<string, array{string, ExitReason, string, string}> category, reason, hired on, what the sentence says of a notification on 02/03/2026 */
    public static function notices(): iterable
    {
        yield 'employee dismissed after three months' => ['employees', ExitReason::PersonalDismissal, '2025-12-02', 'Préavis de la convention (IDCC 1979) : 8 jours, à compter de la notification.'];
        yield 'employee resigning after a year' => ['employees', ExitReason::Resignation, '2025-03-02', '15 jours, à compter'];
        yield 'employee retiring after three months' => ['employees', ExitReason::Retirement, '2025-12-02', '8 jours, à compter'];
        yield 'agent de maîtrise dismissed after three months' => ['supervisors', ExitReason::PersonalDismissal, '2025-12-02', '15 jours, à compter'];
        yield 'employee dismissed after a year' => ['employees', ExitReason::PersonalDismissal, '2025-03-02', '1 mois (légal, le plus long des deux, convention IDCC 1979 ; la convention prévoit 1 mois)'];
        yield 'employee resigning after two years' => ['employees', ExitReason::Resignation, '2024-03-02', '1 mois (conventionnel, convention IDCC 1979 ; la loi ne fixe rien)'];
        yield 'cadre dismissed after a year' => ['executives', ExitReason::PersonalDismissal, '2025-03-02', '3 mois (conventionnel, convention IDCC 1979 ; la loi prévoit 1 mois)'];
        yield 'cadre retiring after ten years, two months at most' => ['executives', ExitReason::Retirement, '2016-03-02', '2 mois (légal, le plus long des deux, convention IDCC 1979 ; la convention prévoit 2 mois)'];
    }

    #[DataProvider('notices')]
    public function testTheNotice(string $category, ExitReason $reason, string $hiredOn, string $expected): void
    {
        self::assertStringContainsString($expected, (string) AgreementNotice::sentence($this->terms()->notice(), $category, '1979', $reason, null, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable('2026-03-02'), self::regulatoryOn('2026-03-31')));
    }

    public function testANoticeInDaysIsNotComparedWithTheLastDay(): void
    {
        $notice = $this->terms()->notice() ?? throw new \LogicException('In force.');
        self::assertSame(8, AgreementNotice::daysOf($notice, 'employees', ExitReason::PersonalDismissal, null, 3));
        self::assertNull(AgreementNotice::daysOf($notice, 'employees', ExitReason::PersonalDismissal, null, 6));
        self::assertNull(AgreementNotice::propose($notice, 'employees', ExitReason::PersonalDismissal, null, 3, null));
        self::assertNull(AgreementNotice::shortfall($notice, 'employees', ExitReason::PersonalDismissal, null, new \DateTimeImmutable('2025-12-02'), new \DateTimeImmutable('2026-03-02'), new \DateTimeImmutable('2026-03-03'), self::regulatoryOn('2026-03-31')));
    }

    private function terms(): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('1979'), self::withAgreement('2026-03-31', '1979'));
    }
}
