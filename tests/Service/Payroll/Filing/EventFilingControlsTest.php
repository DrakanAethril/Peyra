<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ContractBreaker;
use App\Enum\Payroll\ContractEndCode;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitNoticeKind;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipTotals;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Filing\EventFilingControls;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\FiledEnd;
use App\Service\Payroll\Filing\FiledEvent;
use App\Service\Payroll\Filing\FiledExit;
use App\Service\Payroll\Filing\FiledIndividual;
use App\Service\Payroll\Filing\FiledLeave;
use App\Service\Payroll\Filing\FiledNotice;
use App\Service\Payroll\Filing\FiledPay;
use App\Service\Payroll\Filing\FiledReturn;
use App\Service\Payroll\Filing\FiledSickLeave;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\ReportedEnd;
use App\Service\Payroll\Filing\ReportedLeave;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Shared\Money;
use App\Tests\Support\SocialFilingFixtures;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the simulated portal finds in an event reported, and in a month against the events (lot 13, § 3; step 13.2), on
 * Paul Martin (S001), hired on 06/01/2020: written by hand, no database.
 */
final class EventFilingControlsTest extends TestCase
{
    use SocialFilingFixtures;

    /** @return iterable<string, array{string, string, bool, list<string>}> the first day, the last day worked, worked on the first day, what is found */
    public static function lastDays(): iterable
    {
        yield 'the eve' => ['2026-03-10', '2026-03-09', false, []];
        yield 'a Sunday, before a Monday' => ['2026-03-09', '2026-03-08', false, []];
        yield 'Friday, the trap' => ['2026-03-09', '2026-03-06', false, ['A06']];
        yield 'Easter Monday, the eve though a holiday' => ['2026-04-07', '2026-04-06', false, []];
        yield 'the last day really worked before Easter' => ['2026-04-07', '2026-04-03', false, ['A06']];
        yield 'worked on the first day' => ['2026-03-10', '2026-03-10', true, []];
        yield 'worked on the first day, and the eve given' => ['2026-03-10', '2026-03-09', true, ['A06']];
        yield 'the first day given without having worked' => ['2026-03-10', '2026-03-10', false, ['A06']];
        yield 'after the deposit' => ['2026-04-13', '2026-04-11', false, ['R06', 'A06']];
        yield 'before the contract' => ['2020-01-06', '2020-01-05', false, ['R07']];
    }

    /** @param list<string> $expected */
    #[DataProvider('lastDays')]
    public function testTheLastDayWorked(string $firstDay, string $lastWorkedOn, bool $worked, array $expected): void
    {
        $found = $this->found(self::sickLeave($firstDay, $lastWorkedOn, '2026-04-30', $worked));
        self::assertSame($expected, self::codes($found));
        foreach ($found as $anomaly) {
            self::assertDoesNotMatchRegularExpression('/\d/', $anomaly->motive.$anomaly->explanation, 'No date at any level.');
        }
    }

    public function testR08TheEndPrecedesTheLeave(): void
    {
        self::assertSame(['R08 La fin prévue précède le dernier jour travaillé.'], $this->said(self::sickLeave('2026-03-10', '2026-03-09', '2026-03-06')));
        self::assertSame(['R08 La fin prévue précède le premier jour de l’arrêt.'], $this->said(self::sickLeave('2026-03-10', '2026-03-09', '2026-03-09')));
        self::assertSame([], $this->said(self::sickLeave('2026-03-10', '2026-03-09', '2026-03-10')), 'A leave of one day.');
    }

    public function testR09AReturnFollowsTheLastDayWorked(): void
    {
        $return = static fn (string $on): FiledReturn => new FiledReturn(self::filedEmployer(), self::filedPerson(), 'DSN-2026-000001', self::leave('2026-03-10', '2026-03-09', '2026-03-31'), new \DateTimeImmutable($on));
        self::assertSame(['R09 La reprise précède l’arrêt.'], $this->said($return('2026-03-09')));
        self::assertSame([], $this->said($return('2026-03-10')));
    }

    /** @return iterable<string, array{ContractEndCode, ?string, bool}> */
    public static function interviews(): iterable
    {
        yield 'a dismissal without its interview' => [ContractEndCode::OtherDismissal, null, true];
        yield 'after the end' => [ContractEndCode::SeriousMisconduct, '2026-04-01', true];
        yield 'before the end' => [ContractEndCode::EconomicDismissal, '2026-02-02', false];
        yield 'a resignation has none' => [ContractEndCode::Resignation, null, false];
    }

    #[DataProvider('interviews')]
    public function testR10ADismissalDatesItsInterview(ContractEndCode $code, ?string $on, bool $found): void
    {
        $end = self::contractEnd($code, $on, withPrevious: true);
        self::assertSame($found ? ['R10 La date de l’entretien préalable manque, ou suit la fin du contrat.'] : [], $this->said($end));
        self::assertSame($found, MonthlyFilingControls::rejects($this->found($end)));
    }

    public function testTheCommonOnesThenTheDelay(): void
    {
        $event = new FiledSickLeave(self::filedEmployer(null), self::filedPerson(nir: null, street: null), self::leave('2026-03-10', '2026-03-09', '2026-03-31'));
        self::assertSame(['R01', 'R03', 'A07', 'A05'], self::codes(EventFilingControls::of($event, new \DateTimeImmutable('2026-04-10'), new \DateTimeImmutable('2026-04-09'))));
        self::assertSame(['A08 Le salaire de février 2026 n’est pas déclaré : il n’est pas dans Peyra.', 'A05 Signalement en retard : il était attendu le 07/04/2026 au plus tard.'], $this->said(self::contractEnd(ContractEndCode::Resignation), '2026-04-08', '2026-04-07'));
        self::assertSame([], $this->said(self::contractEnd(ContractEndCode::Resignation, withPrevious: true), '2026-04-07', '2026-04-07'), 'On the last day.');
    }

    /** @return iterable<string, array{ExitReason, ?ExitGround, ?ContractBreaker, ?string}> */
    public static function reasons(): iterable
    {
        yield 'resignation' => [ExitReason::Resignation, null, null, '059'];
        yield 'personal dismissal' => [ExitReason::PersonalDismissal, null, null, '020'];
        yield 'serious misconduct' => [ExitReason::PersonalDismissal, ExitGround::SeriousMisconduct, null, '087'];
        yield 'gross misconduct' => [ExitReason::PersonalDismissal, ExitGround::GrossMisconduct, null, '088'];
        yield 'economic dismissal' => [ExitReason::EconomicDismissal, null, null, '014'];
        yield 'conventional termination' => [ExitReason::ConventionalTermination, null, null, '043'];
        yield 'retirement' => [ExitReason::Retirement, null, null, '039'];
        yield 'mandatory retirement' => [ExitReason::MandatoryRetirement, null, null, '038'];
        yield 'fixed term' => [ExitReason::FixedTermEnd, null, null, '031'];
        yield 'apprenticeship' => [ExitReason::ApprenticeshipEnd, null, null, '081'];
        yield 'early, serious misconduct' => [ExitReason::EarlyTermination, ExitGround::SeriousMisconduct, null, '095'];
        yield 'early, gross misconduct' => [ExitReason::EarlyTermination, ExitGround::GrossMisconduct, null, '096'];
        yield 'early, the employer on the fiche' => [ExitReason::EarlyTermination, ExitGround::EmployerInitiative, null, '036'];
        yield 'early, the employer said' => [ExitReason::EarlyTermination, null, ContractBreaker::Employer, '036'];
        yield 'early, the employee' => [ExitReason::EarlyTermination, null, ContractBreaker::Employee, '037'];
        yield 'early, both' => [ExitReason::EarlyTermination, null, ContractBreaker::Both, '084'];
        yield 'early, nobody said' => [ExitReason::EarlyTermination, null, null, null];
        yield 'trial, the employer' => [ExitReason::TrialPeriod, null, ContractBreaker::Employer, '034'];
        yield 'trial, the employee' => [ExitReason::TrialPeriod, null, ContractBreaker::Employee, '035'];
        yield 'trial, both is not one' => [ExitReason::TrialPeriod, null, ContractBreaker::Both, null];
    }

    #[DataProvider('reasons')]
    public function testEachReasonGivesItsCode(ExitReason $reason, ?ExitGround $ground, ?ContractBreaker $breaker, ?string $code): void
    {
        self::assertSame($code, ContractEndCode::of($reason, $ground, $breaker)?->value);
        self::assertSame(null === ContractEndCode::of($reason, $ground, null), [] !== ContractEndCode::breakersToAsk($reason, $ground), 'Asked when the fiche does not say it, and only then.');
    }

    /** @return iterable<string, array{ExitReason, ?string, ?ExitGround, ?string, list<string>}> notified on, waived from, the periods */
    public static function notices(): iterable
    {
        yield 'worked' => [ExitReason::Resignation, '2026-03-02', null, null, ['01 2026-03-02 2026-06-30']];
        yield 'worked, then waived and paid' => [ExitReason::PersonalDismissal, '2026-03-02', null, '2026-05-01', ['01 2026-03-02 2026-04-30', '02 2026-05-01 2026-06-30']];
        yield 'waived from the start' => [ExitReason::PersonalDismissal, '2026-03-02', null, '2026-03-02', ['02 2026-03-02 2026-06-30']];
        yield 'a serious misconduct' => [ExitReason::PersonalDismissal, '2026-06-01', ExitGround::SeriousMisconduct, null, ['90  ']];
        yield 'a trial period' => [ExitReason::TrialPeriod, '2026-06-26', null, null, ['60 2026-06-26 2026-06-30']];
        yield 'a term' => [ExitReason::FixedTermEnd, null, null, null, ['90  ']];
        yield 'a conventional termination' => [ExitReason::ConventionalTermination, '2026-05-04', null, null, ['90  ']];
    }

    /** @param list<string> $expected */
    #[DataProvider('notices')]
    public function testTheNoticeInPeriods(ExitReason $reason, ?string $notifiedOn, ?ExitGround $ground, ?string $waivedFrom, array $expected): void
    {
        $date = static fn (?string $day): ?\DateTimeImmutable => null === $day ? null : new \DateTimeImmutable($day);
        $employee = new Employee(self::createStub(Dossier::class), 'S001', 'Martin', 'Paul', Sex::Male, new \DateTimeImmutable('1980-01-01'), ContractType::Permanent, new \DateTimeImmutable('2020-01-06'));
        $employee->leave($reason, $date($notifiedOn), $date('2026-06-30'), $ground, $date($waivedFrom));
        self::assertSame($expected, array_map(static fn (FiledNotice $notice): string => $notice->kind->value.' '.$notice->from?->format('Y-m-d').' '.$notice->to?->format('Y-m-d'), FiledNotice::of($employee)));
    }

    /** @return iterable<string, array{?SickLeave, list<ReportedLeave>, list<string>}> the days typed, the leaves reported, what is found */
    public static function months(): iterable
    {
        $reported = static fn (string $first = '2026-03-10', string $end = '2026-03-20', bool $worked = false, ?string $return = null): ReportedLeave => new ReportedLeave('S001', 'Martin Paul', 'DSN-2026-000001', self::leave($first, '2026-03-09', $end, $worked), null === $return ? null : 'DSN-2026-000002', null === $return ? null : new \DateTimeImmutable($return));
        $typed = static fn (string $from, string $to): SickLeave => new SickLeave(new \DateTimeImmutable($from), new \DateTimeImmutable($to));
        $differ = ['A03 Les dates d’absence de Martin Paul diffèrent entre le bulletin et le signalement.'];
        yield 'neither' => [null, [], []];
        yield 'typed, not reported' => [$typed('2026-03-10', '2026-03-20'), [], ['A02 Une absence maladie est déclarée pour Martin Paul sans signalement d’arrêt.']];
        yield 'the same' => [$typed('2026-03-10', '2026-03-20'), [$reported()], []];
        yield 'a day apart' => [$typed('2026-03-10', '2026-03-19'), [$reported()], $differ];
        yield 'reported, not typed' => [null, [$reported()], $differ];
        yield 'worked on the first day, absent the next' => [$typed('2026-03-11', '2026-03-20'), [$reported(worked: true)], []];
        yield 'cut short by a return' => [$typed('2026-03-10', '2026-03-15'), [$reported(return: '2026-03-16')], []];
        yield 'a return the payslip ignores' => [$typed('2026-03-10', '2026-03-20'), [$reported(return: '2026-03-16')], $differ];
        yield 'beyond the month, typed up to its end' => [$typed('2026-03-10', '2026-03-31'), [$reported(end: '2026-04-12')], []];
    }

    /**
     * @param list<ReportedLeave> $leaves
     * @param list<string>        $expected
     */
    #[DataProvider('months')]
    public function testTheMonthAgainstTheLeavesReported(?SickLeave $typed, array $leaves, array $expected): void
    {
        self::assertSame($expected, self::sentences(MonthlyFilingControls::of(self::month($typed, $leaves), new \DateTimeImmutable('2026-04-10'), new \DateTimeImmutable('2026-04-15'), 5)));
    }

    /** An exit is said unreported once its five working days are gone: 07/04 for a contract that ended on 31/03. */
    public function testA04WaitsForTheDelay(): void
    {
        $exit = new FiledExit(new \DateTimeImmutable('2026-03-31'), ExitReason::Resignation, null, new \DateTimeImmutable('2026-02-27'), null, false);
        $said = static fn (string $filedOn, ?int $days = 5, array $ends = []): array => self::sentences(MonthlyFilingControls::of(self::month(null, [], $exit, $ends), new \DateTimeImmutable($filedOn), new \DateTimeImmutable('2026-04-15'), $days));

        self::assertSame([], $said('2026-04-08'));
        self::assertSame(['A04 Martin Paul est sorti dans le mois sans signalement de fin de contrat.'], $said('2026-04-09'));
        self::assertSame([], $said('2026-04-09', null), 'Without the value nothing is said late.');
        $end = new ReportedEnd('S001', 'Martin Paul', 'DSN-2026-000001', self::end(ContractEndCode::Resignation, null));
        self::assertSame([], $said('2026-04-09', 5, [$end]));
    }

    public function testAnEventReadsBackAsItWasFrozen(): void
    {
        foreach ([FiledSickLeave::class => self::sickLeave('2026-03-10', '2026-03-09', '2026-03-31'), FiledContractEnd::class => self::contractEnd(ContractEndCode::OtherDismissal, '2026-02-02', withPrevious: true)] as $class => $event) {
            $read = json_decode(json_encode($event->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($read);
            self::assertSame($event->toArray(), $class::fromArray($read)->toArray());
        }
        $months = FiledContractEnd::runs(array_map(static fn (string $month): \DateTimeImmutable => new \DateTimeImmutable($month.'-01'), ['2024-11', '2024-12', '2025-01', '2025-06']));
        self::assertSame(['2024-11 2025-01', '2025-06 2025-06'], array_map(static fn (array $run): string => $run['from']->format('Y-m').' '.$run['to']->format('Y-m'), $months));
        $window = static fn (string $hired, int $age): array => FiledContractEnd::window(new \DateTimeImmutable($hired), new \DateTimeImmutable('2026-03-31'), $age);
        self::assertSame([25, 37, 2], [\count($window('2010-01-04', 54)), \count($window('2010-01-04', 55)), \count($window('2026-02-16', 60))]);
    }

    public function testTheAnomaliesOfAnEventLeadBackToItsForm(): void
    {
        foreach ([SocialAnomalyCode::LastWorkedAfterDeposit, SocialAnomalyCode::ReturnBeforeLeave, SocialAnomalyCode::InterviewUndated, SocialAnomalyCode::LastWorkedIncoherent] as $code) {
            self::assertNotNull($code->correction(), $code->value);
        }
        self::assertNull(SocialAnomalyCode::EventLate->correction());
        self::assertNull(SocialAnomalyCode::PreviousPayMissing->correction());
    }

    private static function leave(string $firstDay, string $lastWorkedOn, string $end, bool $worked = false): FiledLeave
    {
        return new FiledLeave(new \DateTimeImmutable($firstDay), new \DateTimeImmutable($lastWorkedOn), $worked, new \DateTimeImmutable($end), new \DateTimeImmutable($firstDay));
    }

    private static function sickLeave(string $firstDay, string $lastWorkedOn, string $end, bool $worked = false): FiledSickLeave
    {
        return new FiledSickLeave(self::filedEmployer(), self::filedPerson(), self::leave($firstDay, $lastWorkedOn, $end, $worked));
    }

    private static function end(ContractEndCode $code, ?string $interviewOn): FiledEnd
    {
        return new FiledEnd(new \DateTimeImmutable('2026-03-31'), $code, $code->breaker(), new \DateTimeImmutable('2026-03-31'), null === $interviewOn ? null : new \DateTimeImmutable($interviewOn), [new FiledNotice(ExitNoticeKind::None)]);
    }

    private static function contractEnd(ContractEndCode $code, ?string $interviewOn = null, bool $withPrevious = false): FiledContractEnd
    {
        return new FiledContractEnd(self::filedEmployer(), self::filedPerson(), self::end($code, $interviewOn), ['years' => 6, 'months' => 2, 'days' => 26], 41, [], [], self::pay(), $withPrevious ? self::pay() : null, []);
    }

    private static function pay(?SickLeave $typed = null): FiledPay
    {
        $totals = new PayslipTotals(Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero(), BigDecimal::zero(), false, Money::zero(), Money::zero(), Money::zero(), []);

        return FiledPay::ofSnapshot(PayslipSnapshot::toArray(new Payslip([], Money::zero(), null, $totals, PayslipYearToDate::none()), PayslipYearToDate::none()), $typed);
    }

    /**
     * @param list<ReportedLeave> $leaves
     * @param list<ReportedEnd>   $ends
     */
    private static function month(?SickLeave $typed, array $leaves, ?FiledExit $exit = null, array $ends = []): MonthlyFilingContent
    {
        return new MonthlyFilingContent(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31'), self::filedEmployer(), [new FiledIndividual(self::filedPerson(exit: $exit), self::pay($typed))], [], [], [], $leaves, $ends);
    }

    /** @return list<SocialAnomaly> */
    private function found(FiledEvent $event, string $filedOn = '2026-04-10', string $dueOn = '2026-04-30'): array
    {
        return EventFilingControls::of($event, new \DateTimeImmutable($filedOn), new \DateTimeImmutable($dueOn));
    }

    /** @return list<string> « R06 the sentence » */
    private function said(FiledEvent $event, string $filedOn = '2026-04-10', string $dueOn = '2026-04-30'): array
    {
        return self::sentences($this->found($event, $filedOn, $dueOn));
    }

    /**
     * @param list<SocialAnomaly> $anomalies
     *
     * @return list<string>
     */
    private static function sentences(array $anomalies): array
    {
        return array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value.' '.$anomaly->motive, $anomalies);
    }

    /**
     * @param list<SocialAnomaly> $anomalies
     *
     * @return list<string>
     */
    private static function codes(array $anomalies): array
    {
        return array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value, $anomalies);
    }
}
