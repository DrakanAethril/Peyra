<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Payroll\ContractBreaker;
use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitNoticeKind;
use App\Enum\Payroll\PayrollBodyKind;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Enum\Payroll\SocialFilingNature;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipTotals;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Filing\FiledBody;
use App\Service\Payroll\Filing\FiledContract;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledEmployer;
use App\Service\Payroll\Filing\FiledEnd;
use App\Service\Payroll\Filing\FiledExit;
use App\Service\Payroll\Filing\FiledIndividual;
use App\Service\Payroll\Filing\FiledLeave;
use App\Service\Payroll\Filing\FiledNotice;
use App\Service\Payroll\Filing\FiledPay;
use App\Service\Payroll\Filing\FiledPayment;
use App\Service\Payroll\Filing\FiledPerson;
use App\Service\Payroll\Filing\FiledSickLeave;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The DSN of March 2026 of a company of one or two employees, written by hand (lot 13): Paul Martin (S001), net taxable
 * 2 000,00 at 3,50 %, so a tax of 70,00; 560,00 of contributions to the Urssaf. Nothing for the portal to find.
 */
trait SocialFilingFixtures
{
    /**
     * @param list<FiledIndividual>|null $individuals
     */
    private static function filingContent(?array $individuals = null, ?string $nafCode = '43.32A'): MonthlyFilingContent
    {
        return new MonthlyFilingContent(
            new \DateTimeImmutable('2026-03-01'),
            new \DateTimeImmutable('2026-03-31'),
            self::filedEmployer($nafCode),
            $individuals ?? [self::filed()],
            [new FiledBody(PayrollBodyKind::Urssaf, 'Urssaf', '747000001', Money::euros('200'), Money::euros('360'))],
            [new FiledPayment('Urssaf de mars 2026', Money::euros('560'), 0), new FiledPayment('Prélèvement à la source de mars 2026', Money::euros('70'), null)],
            [],
        );
    }

    private static function filedEmployer(?string $nafCode = '43.32A'): FiledEmployer
    {
        return new FiledEmployer('Menuiserie Test', '99941273600014', $nafCode, '1 rue des Essais', null, '87000', 'Limoges', '8.69', '2.1', null, '151.67', '9999');
    }

    private static function filed(string $number = 'S001', string $lastName = 'Martin', ?string $nir = '185037511200100', ?string $street = '3 rue du Lac', string $tax = '70', bool $neutral = false, string $netTaxable = '2000'): FiledIndividual
    {
        $totals = new PayslipTotals(Money::euros('100'), Money::euros('360'), Money::euros($netTaxable), Money::euros($netTaxable), Money::zero(), Money::euros($netTaxable), BigDecimal::of('3.5'), $neutral, Money::euros($tax), Money::euros('1930'), Money::euros('2560'), []);
        $payslip = new Payslip([], Money::euros('2200'), null, $totals, PayslipYearToDate::none());

        return new FiledIndividual(self::filedPerson($number, $lastName, $nir, $street), FiledPay::ofSnapshot(PayslipSnapshot::toArray($payslip, PayslipYearToDate::none())));
    }

    private static function filedPerson(string $number = 'S001', string $lastName = 'Martin', ?string $nir = '185037511200100', ?string $street = '3 rue du Lac', ?FiledExit $exit = null): FiledPerson
    {
        return new FiledPerson(
            $number, $lastName, 'Paul', Sex::Male, new \DateTimeImmutable('1985-03-02'), 'Limoges', 'Française', $nir, $street, '87000', 'Limoges',
            new FiledContract(ContractType::Permanent, new \DateTimeImmutable('2020-01-06'), null, null, null, null, 'Menuisier', '', false, WorkingTime::FullTime, '151.67', Money::euros('2200'), null, null, '9999', null, null),
            $exit,
        );
    }

    /** A sick leave of Paul Martin from Tuesday 10 to 20/03/2026, reported on the day: due on 17/03. */
    private static function leaveFiling(Dossier $dossier, string $number = 'DSN-2026-000009'): SocialFiling
    {
        $day = new \DateTimeImmutable('2026-03-10');
        $event = new FiledSickLeave(self::filedEmployer(), self::filedPerson(), new FiledLeave($day, new \DateTimeImmutable('2026-03-09'), false, new \DateTimeImmutable('2026-03-20'), $day));

        return new SocialFiling($dossier, SocialFilingNature::SickLeave, new \DateTimeImmutable('2026-03-01'), 'S001', $number, 1, null, $event->toArray(), $day, new \DateTimeImmutable('2026-03-17'), [], null);
    }

    /** The end of Paul Martin's contract, a resignation on 31/03/2026, reported that day; no month before March is in the dossier. */
    private static function contractEndFiling(Dossier $dossier, string $number = 'DSN-2026-000010'): SocialFiling
    {
        $day = new \DateTimeImmutable('2026-03-31');
        $event = new FiledContractEnd(
            self::filedEmployer(), self::filedPerson(), new FiledEnd($day, ContractEndCode::Resignation, ContractBreaker::Employee, $day, null, [new FiledNotice(ExitNoticeKind::None)]),
            ['years' => 6, 'months' => 2, 'days' => 26], 41, [], [['from' => new \DateTimeImmutable('2024-03-01'), 'to' => new \DateTimeImmutable('2026-02-01')]],
            self::filed()->pay, null, [],
        );

        return new SocialFiling($dossier, SocialFilingNature::ContractEnd, new \DateTimeImmutable('2026-03-01'), 'S001', $number, 1, null, $event->toArray(), $day, new \DateTimeImmutable('2026-04-08'), [], null);
    }

    /** @param list<SocialAnomalyCode> $anomalies */
    private static function monthlyFiling(Dossier $dossier, string $filedOn, int $rank = 1, array $anomalies = [], ?string $replaces = null, string $dueOn = '2026-04-15', ?MonthlyFilingContent $content = null): SocialFiling
    {
        return new SocialFiling(
            $dossier, SocialFilingNature::Monthly, new \DateTimeImmutable('2026-03-01'), null, \sprintf('DSN-2026-%06d', $rank), $rank, $replaces,
            ($content ?? self::filingContent())->toArray(), new \DateTimeImmutable($filedOn), new \DateTimeImmutable($dueOn),
            array_map(static fn (SocialAnomalyCode $code): SocialAnomaly => SocialAnomaly::of($code, 'Essai.'), $anomalies), null,
        );
    }
}
