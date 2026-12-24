<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Filing\FiledMonthPay;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\Neodes\NeodesBlock;
use App\Service\Payroll\Filing\Neodes\NeodesFile;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\Neodes\NeodesLine;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\NeodesNorm;
use App\Tests\Support\SavesDossiers;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The simulated DSN of a collective time of 39 hours, IDCC 1979 (step 9D.2; cahier technique P26V01, net-entreprises, fiches 2391
 * and 3350): the duration of reference is the legal one, 151.67; the contract's has its structural hours, 169.00; they are
 * part of the base salary (type 010) and have a type of their own (018), prorated in a month with an absence. March 2026:
 *
 * - H01, 39 hours, 2 047,55 + 17,33 h × 14,85 = 2 304,90;
 * - H02, the same, 39 hours not worked nor paid: 2 304,90 ÷ 169 = 13,6385, 531,90; due 1 773,00; 17,33 h → 13,33; 257,35 → 197,96;
 * - H05, a full time of 35 hours: 1 900,00 and 4 hours at 12,5272 × 1,10 = 13,7799, 55,12;
 * - H06, 104 hours a month, 1 300,00.
 *
 * And the meals of the same convention (step 9D.3), at the 4,25 of March 2026: those provided are declared apart (block 54, type 02), the
 * indemnity of the others is gross pay alone.
 */
final class StructuralHoursFilingTest extends KernelTestCase
{
    use NeodesNorm;
    use SavesDossiers;

    private const array MEALS = ['H01' => ['1411' => '44'], 'H02' => ['1411' => '42', '1420' => '2'], 'H06' => ['1420' => '22']];

    public function testTheMonth(): void
    {
        [$dossier] = $this->setUpMonth();
        $sheet = self::getContainer()->get(SocialFilings::class)->sheet($dossier, new \DateTimeImmutable('2026-03-01'));

        self::assertSame([], $sheet->missing);
        self::assertSame([], array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->motive, array_filter($sheet->anomalies, static fn (SocialAnomaly $anomaly): bool => $anomaly->code->isBlocking())));
        $content = $sheet->content;
        self::assertNotNull($content);

        // The content, as the screen of the DSN and the filing kept show it.
        self::assertSame(['169.00', '151.67'], [$content->employer->monthlyHours, $content->employer->legalHours]);
        $read = MonthlyFilingContent::fromArray(json_decode(json_encode($content->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
        $items = [];
        foreach ($read->items as $item) {
            $items['r'.$item->code] = $item;
        }
        $hours = [];
        foreach ($read->individuals as $individual) {
            $pay = FiledMonthPay::of($read->month, $individual->contract->hiredOn, $read->payDay, $individual->pay->payslip(), $items, $individual->pay->sickLeave, $individual->pay->unpaidDays);
            $hours[$individual->number] = [$individual->contract->workingTime->value, (string) $pay->contractHours, (string) $pay->overtimeHours, (string) $pay->absenceHours, (string) $pay->hours()];
        }
        self::assertSame([
            'H01' => ['full_time', '169.00', '0.00', '0.00', '169.00'],
            'H02' => ['full_time', '169.00', '0.00', '39.00', '130.00'],
            'H05' => ['full_time', '151.67', '4.00', '0.00', '155.67'],
            'H06' => ['part_time', '104.00', '0.00', '0.00', '104.00'],
        ], $hours);

        // The technical file.
        $file = self::getContainer()->get(NeodesFiles::class)->ofMonth($dossier, $sheet);
        self::assertNotNull($file);
        self::assertFollowsTheNorm($file, SocialFilingNature::Monthly, '39 hours');
        self::assertSame($file->bytes(), NeodesFiles::write(SocialFilingNature::Monthly, $read, 1, $sheet->today, null, '')->bytes());

        self::assertSame([
            'H01' => ['151.67', '169.00', '10'],
            'H02' => ['151.67', '169.00', '10'],
            'H05' => ['151.67', '151.67', '10'],
            'H06' => ['151.67', '104.00', '20'],
        ], array_map(static fn (array $contracts): array => [$contracts[0]['012'], $contracts[0]['013'], $contracts[0]['014']], $this->blocks($file, 'S21.G00.40')));
        self::assertSame([
            'H01' => ['001' => '2304.90', '002' => '2304.90', '003' => '2304.90', '010' => '2304.90', '018' => '257.35 17.33'],
            'H02' => ['001' => '1773.00', '002' => '1773.00', '010' => '2304.90', '018' => '197.96 13.33'],
            'H05' => ['001' => '1955.12', '002' => '1955.12', '003' => '1955.12', '010' => '1900.00', '017' => '55.12 4.00'],
            'H06' => ['001' => '1300.00', '002' => '1300.00', '003' => '1300.00', '010' => '1300.00'],
        ], array_map(static fn (array $pays): array => array_combine(array_column($pays, '011'), array_map(static fn (array $pay): string => trim($pay['013'].' '.($pay['012'] ?? '')), $pays)), $this->blocks($file, 'S21.G00.51')));
        self::assertSame([
            'H01' => ['01' => '169.00'],
            'H02' => ['01' => '130.00', '02' => '39.00'],
            'H05' => ['01' => '155.67'],
            'H06' => ['01' => '104.00'],
        ], array_map(static fn (array $activities): array => array_column($activities, '002', '001'), $this->blocks($file, 'S21.G00.53')));
    }

    /** The end of a contract of 39 hours carries the same contract, and its last month the same hours. */
    public function testTheEndOfTheContract(): void
    {
        [$dossier, $student] = $this->setUpMonth('2026-03-31');
        $dossier->moveDate(new \DateTimeImmutable('2026-03-31'), new \DateTimeImmutable('2026-12-06 10:00'));
        $draft = new EventDraft(SocialFilingNature::ContractEnd, 'H01');
        $draft->values = ['lastWorkedOn' => '2026-03-31'];
        $outcome = self::getContainer()->get(SocialFilings::class)->report($dossier, $draft, null, $student);
        $file = self::getContainer()->get(NeodesFiles::class)->ofFiling($outcome->filing ?? throw new \LogicException($outcome->refusal.implode(' ', $draft->errors)));

        self::assertFollowsTheNorm($file, SocialFilingNature::ContractEnd, '39 hours');
        $contract = $this->blocks($file, 'S21.G00.40')['H01'][0];
        self::assertSame(['151.67', '169.00', '10'], [$contract['012'], $contract['013'], $contract['014']]);
        self::assertSame(['01' => '169.00'], array_column($this->blocks($file, 'S21.G00.53')['H01'], '002', '001'));
        self::assertSame(['018' => '257.35'], array_intersect_key(array_column($this->blocks($file, 'S21.G00.51')['H01'], '013', '011'), ['018' => true]));
    }

    /**
     * March 2026 has 22 working days, 44 meals for 39 hours a week, 22 for days of 4,80 h. H01 is fed: 44 × 4,25 = 187,00; H02 but for
     * the day the kitchen closed: 42 × 4,25 = 178,50 and 2 × 4,25 = 8,50 of indemnity; H06 is not: 22 × 4,25 = 93,50.
     */
    public function testTheMealsProvidedAreDeclaredApart(): void
    {
        [$dossier] = $this->setUpMonth(meals: self::MEALS);
        $sheet = self::getContainer()->get(SocialFilings::class)->sheet($dossier, new \DateTimeImmutable('2026-03-01'));
        self::assertSame([], array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->motive, array_filter($sheet->anomalies, static fn (SocialAnomaly $anomaly): bool => $anomaly->code->isBlocking())));
        $file = self::getContainer()->get(NeodesFiles::class)->ofMonth($dossier, $sheet);
        self::assertNotNull($file);
        self::assertFollowsTheNorm($file, SocialFilingNature::Monthly, 'the meals');

        self::assertSame([
            'H01' => [['001' => '02', '002' => '187.00', '003' => '01032026', '004' => '31032026', '005' => 'H01-20220502']],
            'H02' => [['001' => '02', '002' => '178.50', '003' => '01032026', '004' => '31032026', '005' => 'H02-20220502']],
        ], $this->blocks($file, 'S21.G00.54'));
        // The gross pay holds them. H01: (2 047,55 + 187,00) ÷ 151,67 = 14,7330, × 1,10 = 16,2063, × 17,33 h = 280,86; with the salary and the
        // meals, 2 515,41. H06: 1 300,00 + 93,50.
        $pays = array_map(static fn (array $pays): array => array_column($pays, '013', '011'), $this->blocks($file, 'S21.G00.51'));
        self::assertSame(['2515.41', '2328.41', '280.86'], [$pays['H01']['001'], $pays['H01']['010'], $pays['H01']['018']]);
        self::assertSame('1393.50', $pays['H06']['001']);

        // The filing kept writes the same file, from its frozen content.
        self::assertNotNull($sheet->content);
        $read = MonthlyFilingContent::fromArray(json_decode(json_encode($sheet->content->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame($file->bytes(), NeodesFiles::write(SocialFilingNature::Monthly, $read, 1, $sheet->today, null, '')->bytes());
    }

    public function testTheEndOfTheContractDeclaresTheMealsToo(): void
    {
        [$dossier, $student] = $this->setUpMonth('2026-03-31', self::MEALS);
        $dossier->moveDate(new \DateTimeImmutable('2026-03-31'), new \DateTimeImmutable('2026-12-06 10:00'));
        $draft = new EventDraft(SocialFilingNature::ContractEnd, 'H01');
        $draft->values = ['lastWorkedOn' => '2026-03-31'];
        $outcome = self::getContainer()->get(SocialFilings::class)->report($dossier, $draft, null, $student);
        $file = self::getContainer()->get(NeodesFiles::class)->ofFiling($outcome->filing ?? throw new \LogicException($outcome->refusal.implode(' ', $draft->errors)));

        self::assertFollowsTheNorm($file, SocialFilingNature::ContractEnd, 'the meals');
        self::assertSame(['H01' => ['187.00']], array_map(static fn (array $blocks): array => array_column($blocks, '002'), $this->blocks($file, 'S21.G00.54')));
    }

    /** The entry of the month: 641400 for what the meals add to the pay, 649000 for those already eaten, taken back off the net. */
    public function testTheMealsInTheEntryOfTheMonth(): void
    {
        [$dossier] = $this->setUpMonth(meals: self::MEALS);
        $statements = self::getContainer()->get(PayrollStatementsReader::class)->of($dossier, new \DateTimeImmutable('2026-03-01'));
        $entry = PayrollEntries::month($statements, 'OD');
        $lines = array_map(static fn (GridLine $line): string => $line->account.' '.($line->debit > 0 ? 'D '.$line->debit : 'C '.$line->credit), $entry->lines);

        // 187,00 + 178,50 + 8,50 + 93,50 = 467,50; 187,00 + 178,50 = 365,50.
        self::assertContains('641400 D 46750', $lines);
        self::assertContains('649000 C 36550', $lines);
        self::assertContains('421000 C '.$statements->totals()['netPay']->cents, $lines);
        self::assertSame($entry->totalDebit(), $entry->totalCredit());
    }

    /** @return array<string, list<array<string, string>>> the blocks of that name by employee, their values by the end of the rubrique */
    private function blocks(NeodesFile $file, string $name): array
    {
        $blocks = [];
        foreach ($file->blocks as $block) {
            if ($block->block === $name) {
                $blocks[(string) $block->employee][] = self::valuesOf($block);
            }
        }

        return $blocks;
    }

    /** @return array<string, string> */
    private static function valuesOf(NeodesBlock $block): array
    {
        return array_combine(array_map(static fn (NeodesLine $line): string => substr($line->rubric, -3), $block->lines), array_map(static fn (NeodesLine $line): string => $line->written, $block->lines));
    }

    /**
     * @param array<string, array<int|string, string>> $meals by employee and rubrique
     *
     * @return array{Dossier, User} H01 resigns on that day, if any
     */
    private function setUpMonth(?string $exitOn = null, array $meals = []): array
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

        $sheet = $container->get(EmployeeSheet::class);
        $book = $container->get(PayslipBook::class);
        foreach ([
            ['H01', 'full_time', '', 204_755, []],
            ['H02', 'full_time', '169', 204_755, ['1200' => '39']],
            ['H05', 'full_time', '151,67', 190_000, ['1101' => '4']],
            ['H06', 'part_time', '104', 130_000, []],
        ] as $rank => [$number, $workingTime, $hours, $salary, $quantities]) {
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate, $draft->nir] = [$number, 'Brun', 'Kevin', 'M', '1999-04-18', '19904421471'.(180 + $rank).'0'];
            [$draft->contractType, $draft->hiredOn, $draft->jobTitle, $draft->status, $draft->agreementLevel] = ['permanent', '2022-05-02', 'Cuisinier', 'non_executive', 'II-2'];
            [$draft->workingTime, $draft->monthlyHours, $draft->baseSalary] = [$workingTime, $hours, $salary];
            $employee = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), $student);
            if ('H01' === $number && null !== $exitOn) {
                $employee->leave(ExitReason::Resignation, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable($exitOn));
            }
            $entityManager->flush();
            $payslip = $book->record($employee, new \DateTimeImmutable('2026-03-01'), new PayslipElements(array_map(BigDecimal::of(...), $quantities + ($meals[$number] ?? [])), absenceMethod: AbsenceMethod::AverageHours), PayslipAdjustments::none());
            self::assertNull($book->validate($payslip, $student));
            $entityManager->flush();
        }

        return [$dossier, $student];
    }
}
