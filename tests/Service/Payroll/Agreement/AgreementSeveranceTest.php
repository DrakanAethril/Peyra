<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\AgreementSeverance;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\DismissalIndemnityClause;
use App\Service\Payroll\Agreement\Clause\RetirementIndemnityClause;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigRational;
use PHPUnit\Framework\TestCase;

/**
 * The indemnities of IDCC 3222 (text of 19 January 2017, Légifrance, read on 5 December 2026): art. 50, dismissal -
 * eight months of seniority, 1/5 of a month's salary a year up to 10 years, 1/3 from 10 to 20, 1/2 beyond, at most
 * 12 months; art. 51, voluntary retirement - 1 month after 10 years, 1,5 after 15, 2,5 after 20, 4 after 30; art. 52,
 * mise à la retraite - the legal dismissal indemnity. Against the law (R1234-2: 1/4 then 1/3; D1237-1: 1/2, 1, 1,5, 2).
 * Every amount worked out by hand here, and by reference/bulletins_4_3c.py (cases 43 to 47).
 */
final class AgreementSeveranceTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAtFifteenYearsTheLawWins(): void
    {
        // 180 months: 1/5 × 120 + 1/3 × 60 = 24 + 20 = 44 twelfths = 3,6667 months; 2 600,00 × 44 ÷ 12 = 9 533,33.
        $months = AgreementSeverance::dismissalMonths($this->dismissalClause(), 177, 180);
        self::assertNotNull($months);
        self::assertTrue($months['months']->isEqualTo(BigRational::ofFraction(11, 3)));
        $conventional = AgreementSeverance::dismissal($this->dismissalClause(), '3222', 177, 180, Money::euros('2600.00'));
        self::assertSame('9533.33', (string) $conventional['amount']->toDecimal());
        // The law: 2 600,00 × (10/4 + 5/3) = 10 833,33 - the higher, the agreement does not win.
        self::assertFalse(AgreementSeverance::agreementWins('highest_with_legal', Money::euros('10833.33'), $conventional['amount']));
        self::assertStringContainsString('1/5 × 120 mois + 1/3 × 60 mois', $conventional['text']);
    }

    public function testAtTwentyFiveYearsTheAgreementWins(): void
    {
        // 300 months: 1/5 × 120 + 1/3 × 120 + 1/2 × 60 = 2 + 3,3333 + 2,5 = 7,8333 months = 20 366,67, against 19 500,00.
        $conventional = AgreementSeverance::dismissal($this->dismissalClause(), '3222', 297, 300, Money::euros('2600.00'));

        self::assertSame('20366.67', (string) $conventional['amount']->toDecimal());
        self::assertTrue(AgreementSeverance::agreementWins('highest_with_legal', Money::euros('19500.00'), $conventional['amount']));
        self::assertStringContainsString('1/5 × 120 mois + 1/3 × 120 mois + 1/2 × 60 mois', $conventional['text']);
    }

    public function testTwelveMonthsAtMost(): void
    {
        // 420 months: 2 + 3,3333 + 1/2 × 180 ÷ 12 = 12,8333 months, capped at 12: 2 600,00 × 12 = 31 200,00.
        $conventional = AgreementSeverance::dismissal($this->dismissalClause(), '3222', 417, 420, Money::euros('2600.00'));

        self::assertSame('31200.00', (string) $conventional['amount']->toDecimal());
        self::assertStringContainsString('12,83 mois, plafonnés à 12 mois', $conventional['text']);
    }

    public function testEightMonthsAtTheNotificationAndCompleteMonthsInProportion(): void
    {
        // Seven months at the notification: no right, whatever the notice adds.
        self::assertNull(AgreementSeverance::dismissalMonths($this->dismissalClause(), 7, 9));
        self::assertTrue(AgreementSeverance::dismissal($this->dismissalClause(), '3222', 7, 9, Money::euros('2000.00'))['amount']->isZero());
        // Eight months, nine at the notice's end: 1/5 × 9 ÷ 12 = 0,15 month; 2 000,00 × 0,15 = 300,00.
        self::assertSame('300.00', (string) AgreementSeverance::dismissal($this->dismissalClause(), '3222', 8, 9, Money::euros('2000.00'))['amount']->toDecimal());
    }

    public function testAVoluntaryRetirementReadsTheLastThresholdReached(): void
    {
        $clause = $this->retirementClause();

        // 9 years: nothing; 10: 1 month; 19: 1,5; 20: 2,5; 30: 4.
        self::assertNull(AgreementSeverance::departureMonths($clause, 9));
        self::assertSame(['1', '3/2', '5/2', '4'], array_map(static fn (int $years): string => (string) AgreementSeverance::departureMonths($clause, $years)['months'], [10, 19, 20, 30]));
        // At 20 years on 2 800,00: 7 000,00, against the law's 1,5 month (4 200,00).
        $departure = AgreementSeverance::departure($clause, '3222', 20, Money::euros('2800.00'));
        self::assertNotNull($departure);
        self::assertSame('7000.00', (string) $departure['amount']->toDecimal());
        self::assertTrue(AgreementSeverance::agreementWins($clause->rule, Money::euros('4200.00'), $departure['amount']));
        self::assertStringContainsString('2,5 mois à partir de 20 ans', $departure['text']);
    }

    public function testAMandatoryRetirementIsTheLegalDismissalIndemnity(): void
    {
        self::assertSame(AgreementSeverance::LEGAL_DISMISSAL, $this->retirementClause()->mandatoryForm);
    }

    public function testTheLawWinsATie(): void
    {
        self::assertFalse(AgreementSeverance::agreementWins('highest_with_legal', Money::euros('100.00'), Money::euros('100.00')));
        self::assertStringContainsString('la légale (100,00', AgreementSeverance::choice(false, Money::euros('100.00'), Money::euros('100.00')));
    }

    private function dismissalClause(): DismissalIndemnityClause
    {
        return AgreementTerms::at(self::agreement(), self::withAgreement('2026-09-30'))->dismissalIndemnity() ?? throw new \LogicException('No dismissal clause.');
    }

    private function retirementClause(): RetirementIndemnityClause
    {
        return AgreementTerms::at(self::agreement(), self::withAgreement('2026-06-30'))->retirementIndemnity() ?? throw new \LogicException('No retirement clause.');
    }
}
