<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ExitReason;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Agreement\AgreementLevelStep;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\AnnualBonusProposal;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Tests\Support\SavesDossiers;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The minimum, the plan, the level that follows and the annual bonus's absences of a dossier under IDCC 2216 (steps 9E.1 to 9E.3). The grid guarantees a month,
 * paid break included, for 35 hours of work: avenant n° 95 from 1 August 2025 (3 B 1 930,11, 5 2 143,66), n° 99 from 1 August 2026 (3 B
 * 1 950,81, 4 B 2 054,33, 5 2 167,03); compared with the base salary and its 5 % of break. SMIC: 12,02 € in January 2026, 12,31
 * since June. Amounts worked out by hand.
 */
final class Agreement2216ControlsTest extends KernelTestCase
{
    use SavesDossiers;

    #[DataProvider('minimums')]
    public function testTheMinimumAgainstTheSalaryAndItsBreak(string $level, string $hours, int $salary, string $month, string $expected): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::lena($level, $salary);
        if ('' !== $hours) {
            [$draft->workingTime, $draft->monthlyHours] = ['part_time', $hours];
        }

        self::assertSame($expected, self::shown($this->controls($this->employee($dossier, $student, $draft), $month))[1]);
    }

    /** @return iterable<string, array{string, string, int, string, string}> level, hours of a part-time contract, salary, month, the convention's line */
    public static function minimums(): iterable
    {
        // 13,461 × 151,67 = 2 041,63, with its break 2 143,71.
        yield 'level 5 on 31 July' => ['5', '', 204_163, '2026-07-01', 'passed Salaire de base et temps de pause au moins égal au minimum conventionnel du niveau 5 (2 143,66 €)'];
        yield 'the same salary on 1 August' => ['5', '', 204_163, '2026-08-01', 'fault Salaire de base de 2 041,63 €, soit 2 143,71 € avec le temps de pause, sous le minimum conventionnel du niveau 5 (2 167,03 €) : à revoir dans la fiche du salarié'];
        // 13,608 × 151,67 = 2 063,93, with its break 2 167,13.
        yield 'raised on 1 August' => ['5', '', 206_393, '2026-08-01', 'passed Salaire de base et temps de pause au moins égal au minimum conventionnel du niveau 5 (2 167,03 €)'];
        // 12,12 × 151,67 = 1 838,24, over the SMIC of January (12,02), under the one of June (12,31).
        yield '3 B in May' => ['3B', '', 183_824, '2026-05-01', 'passed Salaire de base et temps de pause au moins égal au minimum conventionnel du niveau 3B (1 930,11 €)'];
        yield '3 B in June' => ['3B', '', 186_702, '2026-06-01', 'passed Minimum conventionnel du niveau 3B (1 930,11 €) sous le SMIC : le SMIC s’applique'];
        yield '3 B in August' => ['3B', '', 186_702, '2026-08-01', 'passed Minimum conventionnel du niveau 3B (1 950,81 €) sous le SMIC : le SMIC s’applique'];
        // 24 hours a week, 104 a month: 2 054,33 × 104 ÷ 151,67 = 1 408,65; 12,90 × 104 = 1 341,60, with its break 1 408,68.
        yield '4 B, 24 hours' => ['4B', '104', 134_160, '2026-08-01', 'passed Salaire de base et temps de pause au moins égal au minimum conventionnel du niveau 4B (1 408,65 €)'];
        yield '4 B, 24 hours, under' => ['4B', '104', 134_000, '2026-08-01', 'fault Salaire de base de 1 340,00 €, soit 1 407,00 € avec le temps de pause, sous le minimum conventionnel du niveau 4B (1 408,65 €) : à revoir dans la fiche du salarié'];
    }

    /**
     * An executive under a forfait in days (step 9E.5; art. 3 of the avenants): the twelfth of the annual minimum of the contract's days,
     * 41 790 after 36 months in the level since August 2026, 40 230 before - 216 days being the whole forfait.
     */
    #[DataProvider('forfaits')]
    public function testTheMonthOfAForfaitInDays(string $hiredOn, string $days, int $salary, string $expected): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::lena('7', $salary);
        [$draft->status, $draft->hiredOn, $draft->forfaitDays] = ['executive', $hiredOn, $days];
        $employee = $this->employee($dossier, $student, $draft);

        self::assertSame($expected, self::shown($this->controls($employee, '2026-10-01'))[1]);
        self::assertSame('Forfait annuel en jours : '.$days.' jours par an', self::getContainer()->get(PayslipBook::class)->forfaitMention($employee, new \DateTimeImmutable('2026-10-01')));
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function forfaits(): iterable
    {
        yield 'after 36 months' => ['2023-10-31', '216', 348_250, 'passed Salaire de base au moins égal au douzième du minimum annuel d’un forfait de 216 jours au niveau 7 (3 482,50 €)'];
        yield 'before' => ['2023-11-01', '216', 335_250, 'passed Salaire de base au moins égal au douzième du minimum annuel d’un forfait de 216 jours au niveau 7 (3 352,50 €)'];
        // 40 230 × 200 ÷ 216 ÷ 12 = 3 104,17.
        yield 'fewer days, under' => ['2026-02-02', '200', 310_000, 'check Salaire de base de 3 100,00 € sous le douzième du minimum annuel d’un forfait de 200 jours au niveau 7 (3 104,17 €) : ce minimum compte tous les éléments de salaire, il est contrôlé au dernier bulletin de l’année'];
    }

    /**
     * December 2026 checks the year: seven twelfths of 41 340 and five of 41 790, 41 527,50, against twelve months of base salary and
     * the annual bonus - 42 900,00 at 3 300,00 a month, 40 300,00 at 3 100,00.
     */
    #[DataProvider('forfaitYears')]
    public function testTheYearOfAForfaitInDays(int $salary, string $expected): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::lena('7', $salary);
        [$draft->status, $draft->forfaitDays] = ['executive', '216'];

        self::assertSame([$expected], array_values(array_filter(self::shown($this->controls($this->employee($dossier, $student, $draft), '2026-12-01')), static fn (string $control): bool => str_contains($control, 'primes comprises'))));
    }

    /** @return iterable<string, array{int, string}> */
    public static function forfaitYears(): iterable
    {
        yield 'met with the bonus' => [330_000, 'passed Salaire du 01/01/2026 au 31/12/2026, primes comprises (42 900,00 €), au moins égal au minimum annuel d’un forfait de 216 jours au niveau 7 (41 527,50 €)'];
        yield 'under' => [310_000, 'fault Salaire du 01/01/2026 au 31/12/2026, primes comprises, de 40 300,00 € sous le minimum annuel d’un forfait de 216 jours au niveau 7 (41 527,50 €) : il manque 1 227,50 €'];
    }

    /**
     * July without pay for 105 hours: December asks for them and proposes the fifteen days and the twelve months' base pay - eleven at
     * 1 956,54 and 97,78 of break, July at what its payslip paid -, one twelfth of which is the bonus.
     */
    public function testTheAbsencesOfTheAnnualBonus(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $employee = $this->employee($dossier, $student, self::lena('4B', 195_654));
        $book = self::getContainer()->get(PayslipBook::class);
        [$july, $december] = [new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-12-01')];
        $controls = fn (PayslipElements $elements): array => array_values(array_filter(self::shown($this->controls($employee, '2026-12-01', $elements)), static fn (string $control): bool => str_contains($control, 'Prime annuelle')));
        $propose = static fn (): AnnualBonusProposal => $book->annualBonusProposal($employee, $december, $book->plan($dossier)) ?? throw new \LogicException('December has a bonus.');
        $proposal = $propose();
        self::assertSame([0, '0', '24651.84', false], [$proposal->payslips, (string) $proposal->days, (string) $proposal->gross->toDecimal(), $proposal->isBeyond()]);
        self::assertNull($book->annualBonusProposal($employee, $july, $book->plan($dossier)));

        $payslip = $book->record($employee, $july, new PayslipElements(['1200' => BigDecimal::of('105')], absenceMethod: AbsenceMethod::AverageHours), PayslipAdjustments::none());
        self::assertNull($book->validate($payslip, 'professeur'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $proposal = $propose();

        self::assertSame([1, '15.00', '23229.65', true], [$proposal->payslips, (string) $proposal->days, (string) $proposal->gross->toDecimal(), $proposal->isBeyond()]);
        self::assertSame(['check Prime annuelle : les bulletins validés comptent 15 jours d’absence non rémunérée, plus que les 10 jours de la convention ; saisissez-les, la prime est alors le douzième du brut de base des douze mois'], $controls(new PayslipElements()));
        $elements = $proposal->fill(new PayslipElements());
        self::assertSame([], $controls($elements));
        self::assertSame('1935.80', (string) ($book->calculate($employee, $december, $elements, $book->plan($dossier))['payslip'] ?? null)?->row('1030')?->employeeAmount->toDecimal());
    }

    /**
     * An economic dismissal of 31 July, at 52: from December to July eight months at 2 054,32 (1 956,54 and 97,78 of break) make
     * 16 434,56, a twelfth of which is 1 369,55; the validated payslip of June, 105 hours without pay, leaves 15 012,37 - proposed,
     * never put in - and the raise of the convention is to check.
     */
    public function testTheLastPayslipOfAnEconomicDismissal(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::lena('4B', 195_654);
        $draft->birthDate = '1974-04-18';
        $employee = $this->employee($dossier, $student, $draft);
        $book = self::getContainer()->get(PayslipBook::class);
        [$june, $july] = [new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01')];
        $payslip = $book->record($employee, $june, new PayslipElements(['1200' => BigDecimal::of('105')], absenceMethod: AbsenceMethod::AverageHours), PayslipAdjustments::none());
        self::assertNull($book->validate($payslip, 'professeur'));
        $employee->leave(ExitReason::EconomicDismissal, new \DateTimeImmutable('2026-05-29'), new \DateTimeImmutable('2026-07-31'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $controls = fn (PayslipElements $elements): array => array_values(array_filter(self::shown($this->controls($employee, '2026-07-01', $elements)), static fn (string $control): bool => str_starts_with($control, 'check') && !str_contains($control, 'Réduction générale')));
        self::assertSame([
            'check Licenciement économique : indemnité majorée de 20,00 % par la convention (IDCC 2216), sauf reclassement accepté, allocation chômage jusqu’à la retraite à taux plein, préretraite possible ou pension sans abattement ; dans un de ces cas, forcez l’indemnité sans la majoration',
            'check Prime annuelle au prorata : la fiche donne 16 434,56 € de brut de base sur la période de référence, les bulletins validés 15 012,37 € ; reprenez ce montant si les absences ne sont pas de celles que la convention laisse de côté',
        ], $controls(new PayslipElements()));
        $bonus = static fn (PayslipElements $elements): string => (string) ($book->calculate($employee, $july, $elements, $book->plan($dossier))['payslip'] ?? null)?->row('1030')?->employeeAmount->toDecimal();
        self::assertSame('1369.55', $bonus(new PayslipElements()));
        $elements = ($book->annualBonusProposal($employee, $july, $book->plan($dossier)) ?? throw new \LogicException('The bonus is due in proportion.'))->fill(new PayslipElements());
        self::assertSame('1251.03', $bonus($elements));
        self::assertCount(1, $controls($elements));
    }

    /** An executive until 31 August 2024, a supervisor since: dismissed on 31 August 2026 he keeps what he had earned, not on 1 September. */
    #[DataProvider('formerExecutives')]
    public function testTheDismissalOfAFormerExecutive(ExitReason $reason, string $notifiedOn, bool $checked): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::lena('7', 350_000);
        $draft->status = 'executive';
        $employee = $this->employee($dossier, $student, $draft);
        $this->terms($dossier, $student, $employee, '2024-09-01', '5', 260_000);
        $employee->leave($reason, new \DateTimeImmutable($notifiedOn), new \DateTimeImmutable('2026-10-31'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame($checked ? ['check Licenciement moins de 2 ans après la perte du statut de cadre (01/09/2024) : la convention (IDCC 2216) garantit l’indemnité acquise ce jour-là, que Peyra ne calcule pas ; forcez-la si elle dépasse celle du bulletin'] : [], array_values(array_filter(self::shown($this->controls($employee, '2026-10-01')), static fn (string $control): bool => str_contains($control, 'statut de cadre'))));
    }

    /** @return iterable<string, array{ExitReason, string, bool}> */
    public static function formerExecutives(): iterable
    {
        yield 'the last day of the two years' => [ExitReason::PersonalDismissal, '2026-08-31', true];
        yield 'two years' => [ExitReason::PersonalDismissal, '2026-09-01', false];
        yield 'a resignation' => [ExitReason::Resignation, '2026-08-31', false];
    }

    /** The annual bonus, the break and the complementary hours' break, the sick pay of the two periods, the non-executives' provident scheme. */
    public function testThePlanOfTheConvention(): void
    {
        [$dossier] = $this->setUpDossier();
        $items = self::getContainer()->get(PayrollItemRepository::class);

        self::assertSame(['1030', '1050', '1051', '1221', '1226', '2052', '2054'], array_values(array_filter(['1015', '1030', '1050', '1051', '1101', '1102', '1105', '1150', '1155', '1221', '1226', '1350', '1411', '2052', '2054'], static fn (string $code): bool => null !== $items->findOneByCode($dossier, $code))));
        self::assertSame([], self::getContainer()->get(PayrollPlanInstaller::class)->missingAgreement($dossier));
    }

    /** « Passer au niveau 2 B le 02/09/2026 »: the months count from the day the level was given, never from the hire. */
    public function testTheLevelThatFollows(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $agreement = self::getContainer()->get(CollectiveAgreementRepository::class)->findOneByIdcc('2216');
        $today = new \DateTimeImmutable('2026-08-20');
        $step = static function (Employee $employee) use ($agreement, $today): ?string {
            $found = AgreementLevelStep::of($agreement, $employee, $today);

            return null === $found ? null : $found->title().' le '.$found->on->format('d/m/Y').', '.$found->months.' mois après le '.$found->givenOn->format('d/m/Y');
        };
        $draft = self::lena('2A', 186_702);
        [$draft->registrationNumber, $draft->hiredOn] = ['P09', '2026-03-02'];
        $hired = $this->employee($dossier, $student, $draft);
        self::assertSame('Passer au niveau 2 B le 02/09/2026, 6 mois après le 02/03/2026', $step($hired));
        self::assertNull(AgreementLevelStep::of(null, $hired, $today));

        // A raise inside the level moves nothing; the level B already written, there is nothing left to propose.
        $this->terms($dossier, $student, $hired, '2026-06-01', '2A', 190_000);
        self::assertSame('Passer au niveau 2 B le 02/09/2026, 6 mois après le 02/03/2026', $step($hired));
        $this->terms($dossier, $student, $hired, '2026-09-02', '2B', 192_000);
        self::assertNull($step($hired));

        // Promoted from 1 B on 1 June: three months. A level B leads nowhere.
        $draft = self::lena('1B', 186_702);
        [$draft->registrationNumber, $draft->hiredOn] = ['P10', '2025-01-02'];
        $promoted = $this->employee($dossier, $student, $draft);
        self::assertNull($step($promoted));
        $this->terms($dossier, $student, $promoted, '2026-06-01', '2A', 188_000);
        self::assertSame('Passer au niveau 2 B le 01/09/2026, 3 mois après le 01/06/2026', $step($promoted));
    }

    private function terms(Dossier $dossier, User $student, Employee $employee, string $from, string $level, int $salary): void
    {
        $draft = EmployeeDraft::of($employee, $employee->termsAt(new \DateTimeImmutable($from)));
        [$draft->termsFrom, $draft->agreementLevel, $draft->baseSalary] = [$from, $level, $salary];
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $sheet->update($employee, $sheet->check($draft, $dossier, $employee) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /** @return list<string> tone and text of each control */
    private static function shown(PayslipControls $controls): array
    {
        return array_map(static fn (array $item): string => $item['tone'].' '.str_replace(["\u{202F}", "\u{A0}"], ' ', $item['text']), $controls->items);
    }

    private function controls(Employee $employee, string $month, PayslipElements $elements = new PayslipElements()): PayslipControls
    {
        $book = self::getContainer()->get(PayslipBook::class);
        $first = new \DateTimeImmutable($month);
        $plan = $book->plan($employee->getDossier());
        $payslip = $book->calculate($employee, $first, $elements, $plan)['payslip'] ?? throw new \LogicException('The payslip calculates.');
        $check = $book->entryCheck($employee, $first, $elements, PayslipAdjustments::none(), $payslip, $plan, Assistance::at(AssistanceLevel::Blocking));

        return $book->controls($employee, $first, $elements, $payslip, $check);
    }

    private function employee(Dossier $dossier, User $student, EmployeeDraft $draft): Employee
    {
        $sheet = self::getContainer()->get(EmployeeSheet::class);
        $employee = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $employee;
    }

    private static function lena(string $level, int $baseSalary): EmployeeDraft
    {
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['P07', 'Aubry', 'Léna', 'F', '1999-04-18'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2022-05-02'];
        [$draft->jobTitle, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Hôtesse de caisse', 'non_executive', 'full_time', $level];
        $draft->baseSalary = $baseSalary;

        return $draft;
    }

    /** @return array{0: Dossier, 1: User} */
    private function setUpDossier(): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $entityManager->flush();
        $student = new User('uid:ines', 'ines.morel', 'Inès Morel', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
        $entityManager->persist($student);
        $dossier = $this->savedDossier(DossierKind::Student, $student);
        $container->get(DossierContext::class)->enter($dossier);
        $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
        $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('2216'));
        $entityManager->persist($establishment);
        $entityManager->flush();
        $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
        $entityManager->flush();

        return [$dossier, $student];
    }
}
