<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementCategory;
use App\Service\Payroll\Agreement\AgreementPending;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a payslip under IDCC 2216 depends on and Peyra does not calculate yet (steps 9E.5 and 9E.6 build it): it is said on that
 * payslip, and on no other - neither a month without sickness nor another agreement.
 */
final class AgreementPendingTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    #[DataProvider('payslips')]
    public function testAPayslipSaysWhatItLacks(string $idcc, string $category, bool $sick, ?ExitReason $exit, int $age, ?string $expected): void
    {
        $terms = AgreementTerms::at(self::agreement($idcc), self::withAgreement('2026-09-30', $idcc));
        $executive = 'executives' === $category;

        $pending = AgreementPending::of($terms, new AgreementCategory($category, $category, $executive), new PayslipElements($sick ? ['1210' => BigDecimal::of('14')] : []), $exit, $age);

        self::assertSame(null === $expected ? null : ['fault' => true, 'text' => 'Bulletin incomplet : Peyra ne calcule pas encore '.$expected.' de la convention (IDCC 2216)'], $pending);
    }

    /** The annual bonus of a contract that ended before December, owed in proportion (art. 3.6.2). */
    public function testTheBonusOfAContractThatEnded(): void
    {
        $terms = AgreementTerms::at(self::agreement('2216'), self::withAgreement('2026-09-30', '2216'));

        self::assertSame(['fault' => true, 'text' => 'Bulletin incomplet : Peyra ne calcule pas encore l’allocation de départ à la retraite et la prime annuelle au prorata d’un départ de la convention (IDCC 2216)'],
            AgreementPending::of($terms, new AgreementCategory('employees', 'employees', false), new PayslipElements(), ExitReason::Retirement, 64, true));
    }

    /** @return iterable<string, array{string, string, bool, ?ExitReason, int, ?string}> */
    public static function payslips(): iterable
    {
        $forfait = 'le minimum annuel d’un cadre au forfait en jours';
        yield 'an ordinary month' => ['2216', 'employees', false, null, 30, null];
        yield 'a sick leave' => ['2216', 'employees', true, null, 30, 'le maintien de salaire en cas de maladie'];
        yield 'an executive' => ['2216', 'executives', false, null, 30, $forfait];
        yield 'an executive dismissed' => ['2216', 'executives', true, ExitReason::PersonalDismissal, 55, $forfait.', le maintien de salaire en cas de maladie et l’indemnité de licenciement des cadres'];
        yield 'an employee dismissed: the law’s indemnity' => ['2216', 'employees', false, ExitReason::PersonalDismissal, 55, null];
        yield 'an economic dismissal at 49' => ['2216', 'employees', false, ExitReason::EconomicDismissal, 49, null];
        yield 'an economic dismissal at 50' => ['2216', 'employees', false, ExitReason::EconomicDismissal, 50, 'la majoration d’un licenciement économique'];
        yield 'a retirement' => ['2216', 'supervisors', false, ExitReason::Retirement, 64, 'l’allocation de départ à la retraite'];
        yield 'a resignation' => ['2216', 'supervisors', false, ExitReason::Resignation, 64, null];
        foreach (['3222', '1486', '1979'] as $idcc) {
            yield 'nothing under '.$idcc => [$idcc, 'executives', true, ExitReason::EconomicDismissal, 60, null];
        }
    }
}
