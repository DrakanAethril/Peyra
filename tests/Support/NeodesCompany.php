<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitNoticeKind;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\FiledHours;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollBodyKind;
use App\Enum\Payroll\PayrollCeiling;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayslipLine;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipExplanation;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipTotals;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Filing\FiledBody;
use App\Service\Payroll\Filing\FiledContract;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledEmployer;
use App\Service\Payroll\Filing\FiledEnd;
use App\Service\Payroll\Filing\FiledExit;
use App\Service\Payroll\Filing\FiledIndividual;
use App\Service\Payroll\Filing\FiledItem;
use App\Service\Payroll\Filing\FiledLeave;
use App\Service\Payroll\Filing\FiledNotice;
use App\Service\Payroll\Filing\FiledPay;
use App\Service\Payroll\Filing\FiledPayment;
use App\Service\Payroll\Filing\FiledPerson;
use App\Service\Payroll\Filing\FiledReturn;
use App\Service\Payroll\Filing\FiledSickLeave;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\ReportedEnd;
use App\Service\Payroll\Filing\ReportedLeave;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * March 2026 of a company of three, written by hand for its technical files (lot 13, § 4), its names chosen for what the
 * encoding refuses: Éloïse D’Arcy–Lefèvre with 8 hours of overtime; Łukasz Nowak, born abroad, on sick leave from the 10th;
 * Zoé Lecœur, whose fixed-term contract ends on the 31st with a paid leave and an end-of-contract indemnity.
 */
final class NeodesCompany
{
    public static function month(): MonthlyFilingContent
    {
        return new MonthlyFilingContent(
            self::day('2026-03-01'), self::day('2026-03-31'), self::employer(),
            [new FiledIndividual(self::eloise(), self::eloisePay()), new FiledIndividual(self::lukasz(), self::lukaszPay()), new FiledIndividual(self::zoe(), self::zoePay())],
            [
                new FiledBody(PayrollBodyKind::Retirement, 'Caisse de retraite', 'FICTIF-RC-1', Money::euros('300'), Money::euros('512.34')),
                new FiledBody(PayrollBodyKind::Urssaf, 'Urssaf', 'URSSAF 001', Money::euros('900.5'), Money::euros('1445')),
                new FiledBody(PayrollBodyKind::Health, 'Mutuelle', 'MUT-1', Money::euros('30'), Money::euros('30')),
            ],
            [new FiledPayment('Retraite', Money::euros('812.34'), 0), new FiledPayment('Urssaf', Money::euros('2345.5'), 1), new FiledPayment('Mutuelle', Money::euros('60'), 2), new FiledPayment('Prélèvement à la source', Money::euros('129.49'), null)],
            self::items(),
            [new ReportedLeave('S002', 'Nowak Łukasz', 'DSN-2026-000001', self::lukaszLeave(), 'DSN-2026-000002', self::day('2026-03-17'))],
            [new ReportedEnd('S003', 'Lecœur Zoé', 'DSN-2026-000003', self::zoeEnd())],
        );
    }

    public static function leave(): FiledSickLeave
    {
        return new FiledSickLeave(self::employer(), self::lukasz(), self::lukaszLeave());
    }

    public static function return(): FiledReturn
    {
        return new FiledReturn(self::employer(), self::lukasz(), 'DSN-2026-000001', self::lukaszLeave(), self::day('2026-03-17'));
    }

    public static function end(): FiledContractEnd
    {
        return new FiledContractEnd(
            self::employer(), self::zoe(), self::zoeEnd(), ['years' => 0, 'months' => 2, 'days' => 27], 25, [], [], self::zoePay(),
            self::pay([self::row('1000', PayrollItemKind::Gross, '151.67', '2000')], '2000', '1580', '0', '1600'), self::items(),
        );
    }

    private static function employer(): FiledEmployer
    {
        return new FiledEmployer('L’Œuvre d’Élise – menuiserie & agencement', '99941273600014', '16.23Z', '2 bis, rue de l’Église', 'Bâtiment « C »', '42600', 'Saint-Étienne-le-Molard Cedex 2', '8.69', '2.1', null, '151.67', '3222');
    }

    private static function eloise(): FiledPerson
    {
        return new FiledPerson('S001', 'D’Arcy–Lefèvre', 'Éloïse', Sex::Female, self::day('1979-06-14'), 'Boën-sur-Lignon (42)', 'Française', '279064221803112', '14 rue de l’Œillet', '42130', 'Boën-sur-Lignon', self::contract(ContractType::Permanent, '2019-03-04', 'Menuisière d’agencement – atelier', 'Ouvrier', '2200'), null);
    }

    private static function lukasz(): FiledPerson
    {
        return new FiledPerson('S002', 'Nowak', 'Łukasz', Sex::Male, self::day('1990-01-05'), 'Kraków', 'Polonaise', '190019912200145', '3 place Aimé-Césaire', '42600', 'Montbrison', self::contract(ContractType::Permanent, '2021-09-01', 'Poseur', 'Ouvrier, employé', '2200'), null);
    }

    private static function zoe(): FiledPerson
    {
        return new FiledPerson('S003', 'Lecœur', 'Zoé', Sex::Female, self::day('2000-11-30'), 'Montbrison', 'Française', '200114214700278', '8 chemin des Écoliers', '42600', 'Écotay-l’Olme', self::contract(ContractType::FixedTerm, '2026-01-05', 'Aide-comptable', 'Employé', '2000', '2026-03-31', 'Accroissement temporaire d’activité'), new FiledExit(self::day('2026-03-31'), ExitReason::FixedTermEnd, null, null, null, false));
    }

    private static function contract(ContractType $type, string $hiredOn, string $job, string $status, string $salary, ?string $endsOn = null, ?string $reason = null): FiledContract
    {
        return new FiledContract($type, self::day($hiredOn), null === $endsOn ? null : self::day($endsOn), $reason, null, null, $job, '', false, WorkingTime::FullTime, '151.67', Money::euros($salary), null, null, '3222', $status, 'Niveau 3, échelon 1 (coefficient 135)');
    }

    private static function lukaszLeave(): FiledLeave
    {
        return new FiledLeave(self::day('2026-03-10'), self::day('2026-03-09'), false, self::day('2026-03-20'), self::day('2026-03-10'));
    }

    private static function zoeEnd(): FiledEnd
    {
        return new FiledEnd(self::day('2026-03-31'), ContractEndCode::FixedTermEnd, null, self::day('2026-03-31'), null, [new FiledNotice(ExitNoticeKind::None)]);
    }

    private static function eloisePay(): FiledPay
    {
        return self::pay([self::row('1000', PayrollItemKind::Gross, '151.67', '2200'), self::row('1010', PayrollItemKind::Gross, '8', '145.04'), self::row('2100', PayrollItemKind::Contribution, '2304', '66.82', PayslipLine::CsgCrdsNonDeductible), self::row('2200', PayrollItemKind::Contribution, '100', '30', PayslipLine::ComplementaryHealth, '30')], '2345.04', '1850', '64.75', '1870.5', '145.04');
    }

    private static function lukaszPay(): FiledPay
    {
        return self::pay([self::row('1000', PayrollItemKind::Gross, '151.67', '2200'), self::row('1100', PayrollItemKind::Gross, '35', '-507.69')], '1692.31', '1340', '0', '1355', '0', new SickLeave(self::day('2026-03-10'), self::day('2026-03-16')));
    }

    private static function zoePay(): FiledPay
    {
        return self::pay([self::row('1000', PayrollItemKind::Gross, '151.67', '2000'), self::row('1320', PayrollItemKind::Gross, '1', '460'), self::row('1500', PayrollItemKind::Gross, '6000', '600')], '3060', '2415', '64.74', '2440');
    }

    /** @param list<PayslipRow> $rows */
    private static function pay(array $rows, string $gross, string $taxable, string $tax, string $social, string $overtime = '0', ?SickLeave $sickLeave = null): FiledPay
    {
        $amount = Money::euros($gross);
        foreach (['2000' => $gross, '2010' => $gross, '2020' => $gross, '2030' => (string) $amount->toDecimal()->multipliedBy('0.9825')] as $code => $base) {
            $rows[] = self::row((string) $code, PayrollItemKind::Contribution, $base, '10');
        }
        $totals = new PayslipTotals(Money::euros('200'), Money::euros('400'), Money::euros($social), Money::euros($taxable), Money::euros($overtime), Money::euros($social), BigDecimal::of('3.5'), '0' === $tax, Money::euros($tax), Money::euros($social)->minus(Money::euros($tax)), $amount->plus(Money::euros('400')), []);

        return FiledPay::ofSnapshot(PayslipSnapshot::toArray(new Payslip($rows, $amount, null, $totals, PayslipYearToDate::none()), PayslipYearToDate::none()), $sickLeave);
    }

    private static function row(string $code, PayrollItemKind $kind, string $base, string $amount, ?PayslipLine $line = null, ?string $employer = null): PayslipRow
    {
        return new PayslipRow($code, 'Rubrique '.$code, $kind, BigDecimal::of($base), null, null, null, Money::euros($amount), new PayslipExplanation('', '', ''), employerAmount: null === $employer ? null : Money::euros($employer), line: $line);
    }

    /** @return list<FiledItem> */
    private static function items(): array
    {
        $item = static fn (string $code, PayrollBase $base, PayrollCeiling $ceiling = PayrollCeiling::None, ?FiledHours $hours = null): FiledItem => new FiledItem($code, $base, $ceiling, null, null, null, $hours);

        return [
            $item('1000', PayrollBase::ContractHours, hours: FiledHours::Contract), $item('1010', PayrollBase::EnteredHours, hours: FiledHours::Overtime), $item('1100', PayrollBase::EnteredHours, hours: FiledHours::Absence),
            $item('1320', PayrollBase::LeaveCompensation), $item('1500', PayrollBase::FixedTermEnd),
            $item('2000', PayrollBase::Gross), $item('2010', PayrollBase::Gross, PayrollCeiling::Tranche1), $item('2020', PayrollBase::Gross, PayrollCeiling::FourCeilings), $item('2030', PayrollBase::CsgBase),
        ];
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day);
    }
}
