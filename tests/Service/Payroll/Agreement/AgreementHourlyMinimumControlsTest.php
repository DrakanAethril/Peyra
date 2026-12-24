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
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The « Contrôles » card and the plan of a dossier under IDCC 1979 (step 9D.1), 39 hours a week, 169 a month. Grids: avenant n° 33 from
 * 1 December 2024 (III-2 13.54, I-1 12.00), n° 36 from 1 November 2026 (III-2 13.81, II-2 12.80, I-1 12.31, I-2 12.37). The base
 * salary pays 151.67 hours, the 17.33 others are structural overtime, compared at the same rate. SMIC: 12.02 € in January 2026,
 * 12.31 since June. Amounts worked out by hand.
 */
final class AgreementHourlyMinimumControlsTest extends KernelTestCase
{
    use SavesDossiers;

    #[DataProvider('minimums')]
    public function testTheMinimumOfAnHourAgainstTheBaseSalary(string $level, string $hours, int $salary, string $month, string $tone, string $smic, string $minimum): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::kevin($level, $salary);
        if ('' !== $hours) {
            [$draft->workingTime, $draft->monthlyHours] = ['part_time', $hours];
        }

        $items = self::shown($this->controls($this->employee($dossier, $student, $draft), $month));

        self::assertStringStartsWith('fault Bulletin incomplet : Peyra ne calcule pas encore', $items[0], 'Said first, until steps 9D.3 to 9D.5.');
        self::assertSame([$smic, $tone.' '.$minimum], [$items[1], $items[2]]);
    }

    /** @return iterable<string, array{string, string, int, string, string, string, string}> level, hours of a part-time contract, salary, month, tone, the SMIC's line, the convention's */
    public static function minimums(): iterable
    {
        // 13,54 × 151,67 = 2 053,61; 13,54 × 169 = 2 288,26.
        yield 'III-2 in October' => ['III-2', '', 205_361, '2026-10-01', 'passed', 'passed Salaire horaire de 13,54 € au moins égal au SMIC (12,31 €)', 'Salaire de base, heures structurelles comptées au taux de base, au moins égal au minimum conventionnel du niveau III-2 (13,54 € × 169,00 h = 2 288,26 €)'];
        yield 'the same salary in November' => ['III-2', '', 205_361, '2026-11-01', 'fault', 'passed Salaire horaire de 13,54 € au moins égal au SMIC (12,31 €)', 'Salaire de base de 2 053,61 €, soit 2 288,26 € avec les heures structurelles au taux de base, sous le minimum conventionnel du niveau III-2 (13,81 € × 169,00 h = 2 333,89 €) : à revoir dans la fiche du salarié'];
        // 13,81 × 151,67 = 2 094,56.
        yield 'raised in November' => ['III-2', '', 209_456, '2026-11-01', 'passed', 'passed Salaire horaire de 13,81 € au moins égal au SMIC (12,31 €)', 'Salaire de base, heures structurelles comptées au taux de base, au moins égal au minimum conventionnel du niveau III-2 (13,81 € × 169,00 h = 2 333,89 €)'];
        // The SMIC of June, 1 867,02 a month.
        yield 'I-1 under the SMIC in October' => ['I-1', '', 186_702, '2026-10-01', 'passed', 'passed Salaire horaire de 12,3098 € au moins égal au SMIC (12,31 €)', 'Minimum conventionnel du niveau I-1 (12,00 € × 169,00 h = 2 028,00 €) sous le SMIC : le SMIC s’applique'];
        yield 'I-1 at the grid, under the SMIC' => ['I-1', '', 182_004, '2026-10-01', 'passed', 'fault Salaire horaire de 12 € sous le SMIC (12,31 €) : à revoir dans la fiche du salarié', 'Minimum conventionnel du niveau I-1 (12,00 € × 169,00 h = 2 028,00 €) sous le SMIC : le SMIC s’applique'];
        yield 'I-1 at the SMIC of November' => ['I-1', '', 186_702, '2026-11-01', 'passed', 'passed Salaire horaire de 12,3098 € au moins égal au SMIC (12,31 €)', 'Salaire de base, heures structurelles comptées au taux de base, au moins égal au minimum conventionnel du niveau I-1 (12,31 € × 169,00 h = 2 080,39 €)'];
        // 25 hours a week: 108,33 a month, no overtime in them. 13,81 × 108,33 = 1 496,04.
        yield 'part-time, 25 hours' => ['III-2', '108,33', 149_604, '2026-11-01', 'passed', 'passed Salaire horaire de 13,81 € au moins égal au SMIC (12,31 €)', 'Salaire de base au moins égal au minimum conventionnel du niveau III-2 (13,81 € × 108,33 h = 1 496,04 €)'];
        yield 'part-time, 25 hours, under' => ['III-2', '108,33', 140_000, '2026-11-01', 'fault', 'passed Salaire horaire de 12,9235 € au moins égal au SMIC (12,31 €)', 'Salaire de base de 1 400,00 € sous le minimum conventionnel du niveau III-2 (13,81 € × 108,33 h = 1 496,04 €) : à revoir dans la fiche du salarié'];
        // 12,70 × 151,67 = 1 926,21, 12,70 × 169 = 2 146,30; 12,80 × 169 = 2 163,20.
        yield 'II-2 at 12.70 in November' => ['II-2', '', 192_621, '2026-11-01', 'fault', 'passed Salaire horaire de 12,7 € au moins égal au SMIC (12,31 €)', 'Salaire de base de 1 926,21 €, soit 2 146,30 € avec les heures structurelles au taux de base, sous le minimum conventionnel du niveau II-2 (12,80 € × 169,00 h = 2 163,20 €) : à revoir dans la fiche du salarié'];
    }

    /** What is not calculated yet stops the validation at B by itself; the rate under the minimum is a second fault. */
    public function testARateUnderTheMinimumBlocksAtLevelB(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $employee = $this->employee($dossier, $student, self::kevin('II-2', 192_621));
        self::assertSame([1, 2], [$this->controls($employee, '2026-10-01')->faults(), $this->controls($employee, '2026-11-01')->faults()]);

        $book = self::getContainer()->get(PayslipBook::class);
        $payslip = $book->record($employee, new \DateTimeImmutable('2026-11-01'), new PayslipElements(), PayslipAdjustments::none());
        self::assertSame('2 contrôles du bulletin sont en défaut : revoyez-les avant de valider.', $book->validate($payslip, $student, Assistance::at(AssistanceLevel::Blocking)));
    }

    /**
     * Avenant n° 35: the first year 35 % and the second 45 % for a minor, of the higher of the SMIC and the minimum of the year's
     * level. 35 % × 1 867,02 = 653,46; 45 % = 840,16; from November I-2 is over the SMIC: 45 % × (12,37 × 151,67 = 1 876,16) = 844,27.
     */
    public function testAnApprenticeIsPaidOnTheLevelOfTheYearOfContract(): void
    {
        [$dossier, $student] = $this->setUpDossier();
        $draft = self::kevin('III-1', 84_016);
        [$draft->registrationNumber, $draft->birthDate, $draft->hiredOn] = ['H13', '2009-01-10', '2025-09-01'];
        [$draft->contractType, $draft->contractEndsOn, $draft->diploma] = ['apprenticeship', '2027-08-31', 'CAP'];
        $apprentice = $this->employee($dossier, $student, $draft);

        $agreementLine = fn (string $month): string => self::shown($this->controls($apprentice, $month))[2];
        self::assertSame('passed Salaire d’apprenti au moins égal au minimum de la convention (35 % du SMIC, 653,46 €)', $agreementLine('2026-08-01'));
        self::assertSame('passed Salaire d’apprenti au moins égal au minimum de la convention (45 % du SMIC, 840,16 €)', $agreementLine('2026-09-01'));
        self::assertSame('fault Salaire d’apprenti de 840,16 € sous le minimum de la convention (45 % du minimum du niveau I-2, 844,27 €) : à revoir dans la fiche du salarié', $agreementLine('2026-11-01'));
    }

    /** Its own overtime bands (1101, 1102) and its structural hours (1105), no premium for a public holiday worked (1150); the scheme of the branch waits for step 9D.5. */
    public function testThePlanOfTheConvention(): void
    {
        [$dossier] = $this->setUpDossier();
        $items = self::getContainer()->get(PayrollItemRepository::class);

        self::assertSame(['1101', '1102', '1105'], array_values(array_filter(['1015', '1101', '1102', '1105', '1150', '1350', '2052', '2054'], static fn (string $code): bool => null !== $items->findOneByCode($dossier, $code))));
        self::assertSame([], self::getContainer()->get(PayrollPlanInstaller::class)->missingAgreement($dossier));
    }

    /** @return list<string> tone and text of each control */
    private static function shown(PayslipControls $controls): array
    {
        return array_map(static fn (array $item): string => $item['tone'].' '.str_replace(["\u{202F}", "\u{A0}"], ' ', $item['text']), $controls->items);
    }

    private function controls(Employee $employee, string $month): PayslipControls
    {
        $book = self::getContainer()->get(PayslipBook::class);
        $first = new \DateTimeImmutable($month);
        $plan = $book->plan($employee->getDossier());
        $elements = new PayslipElements();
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

    private static function kevin(string $level, int $baseSalary): EmployeeDraft
    {
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['H07', 'Brun', 'Kevin', 'M', '1999-04-18'];
        [$draft->contractType, $draft->hiredOn] = ['permanent', '2022-05-02'];
        [$draft->jobTitle, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Cuisinier', 'non_executive', 'full_time', $level];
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
        $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '169.00');
        $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('1979'));
        $entityManager->persist($establishment);
        $entityManager->flush();
        $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
        $entityManager->flush();

        return [$dossier, $student];
    }
}
