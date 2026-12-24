<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayslipLine;
use App\Enum\Payroll\SocialFilingNature;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Filing\FiledItem;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\Neodes\NeodesBlock;
use App\Service\Payroll\Filing\Neodes\NeodesFile;
use App\Service\Payroll\Filing\Neodes\NeodesFiles;
use App\Service\Payroll\Filing\Neodes\NeodesLine;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Tests\Support\NeodesNorm;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The technical file of every month of the delivered companies (lot 13, § 4; step 13.4), against the norm and against the
 * payslips it is read from: an amount of the file is an amount of a payslip, or the sum of its lines.
 */
final class DemonstrationFilesTest extends KernelTestCase
{
    use NeodesNorm;

    /** @return iterable<string, array{?string}> */
    public static function companies(): iterable
    {
        yield 'Menuiserie Vasseur' => [null];
        yield 'Expertise Trois Rivières' => ['trois-rivieres'];
        yield 'Alvéole Ingénierie' => ['alveole'];
        yield 'Auberge des Hautes-Fourmes' => ['hautes-fourmes'];
        yield 'Le Panier des Sucs' => ['panier-des-sucs'];
    }

    #[DataProvider('companies')]
    public function testEveryMonthFollowsTheNormAndThePayslips(?string $case): void
    {
        $dossier = $this->yearTemplate($case);
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier): void {
            $filings = self::getContainer()->get(SocialFilings::class);
            $files = self::getContainer()->get(NeodesFiles::class);
            foreach ($filings->months($dossier) as $month) {
                $period = $month->format('Y-m');
                $sheet = $filings->sheet($dossier, $month);
                $content = $sheet->content;
                $file = $files->ofMonth($dossier, $sheet);
                self::assertNotNull($content);
                self::assertNotNull($file);
                self::assertFollowsTheNorm($file, SocialFilingNature::Monthly, $period);
                self::assertAgreesWithThePayslips($content, $file, $period);
                // Frozen then read back: the same bytes.
                $read = MonthlyFilingContent::fromArray(json_decode(json_encode($content->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
                self::assertSame($file->bytes(), NeodesFiles::write(SocialFilingNature::Monthly, $read, 1, $sheet->today, null, '')->bytes(), $period);
            }
        });
    }

    /** @return iterable<string, array{?string, string, string, string}> company, employee, last day, code of the reason */
    public static function ends(): iterable
    {
        yield 'a fixed-term contract' => [null, 'S011', '2026-09-30', '031'];
        yield 'a retirement' => ['trois-rivieres', 'T08', '2026-09-30', '039'];
        yield 'another fixed-term contract' => ['trois-rivieres', 'T10', '2026-06-30', '031'];
        yield 'a resignation' => ['alveole', 'A14', '2026-06-01', '059'];
        yield 'a seasonal contract' => ['hautes-fourmes', 'H12', '2026-09-30', '031'];
        yield 'a dismissal' => ['hautes-fourmes', 'H14', '2026-12-15', '020'];
        yield 'a resignation in a shop' => ['panier-des-sucs', 'P14', '2026-06-15', '059'];
        yield 'a summer contract' => ['panier-des-sucs', 'P15', '2026-08-31', '031'];
    }

    /** The end of a contract carries its last two months, as the payslips say them; the DSN of the month repeats it. */
    #[DataProvider('ends')]
    public function testTheEndsOfContractFollowTheNorm(?string $case, string $employee, string $lastDay, string $code): void
    {
        $dossier = $this->yearTemplate($case);
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier, $employee, $lastDay, $code): void {
            $file = $this->report($dossier, SocialFilingNature::ContractEnd, $employee, ['lastWorkedOn' => $lastDay]);
            self::assertFollowsTheNorm($file, SocialFilingNature::ContractEnd, $employee);
            self::assertSame($code, self::values($file->blocks, 'S21.G00.62')[0]['002']);
            self::assertSame(['02', '01'], array_column(self::values($file->blocks, 'S21.G00.50'), '020'), 'The month before, then the last one.');
            $this->assertRepeated($dossier, $lastDay, 'S21.G00.62', ['002' => $code]);
        });
    }

    public function testASickLeaveThenItsReturn(): void
    {
        $dossier = $this->yearTemplate(null);
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier): void {
            $leave = $this->report($dossier, SocialFilingNature::SickLeave, 'S002', ['firstDay' => '2026-11-10', 'lastWorkedOn' => '2026-11-09', 'expectedEnd' => '2026-11-20', 'noticedOn' => '2026-11-10']);
            self::assertFollowsTheNorm($leave, SocialFilingNature::SickLeave, 'leave');
            self::assertSame('SIMULATION-DSN-2026-000001.txt', $leave->name);
            $return = $this->report($dossier, SocialFilingNature::EarlyReturn, 'S002', ['returnOn' => '2026-11-17'], 'DSN-2026-000001');
            self::assertFollowsTheNorm($return, SocialFilingNature::EarlyReturn, 'return');
            self::assertSame(['1', '2'], [self::values($leave->blocks, 'S20.G00.05')[0]['004'], self::values($return->blocks, 'S20.G00.05')[0]['004']], 'The events of the dossier follow each other.');
            $this->assertRepeated($dossier, '2026-11-30', 'S21.G00.60', ['002' => '09112026', '010' => '17112026']);
        });
    }

    /** The sick leave of the hotel's waiter, 8 to 30 September: reported, then repeated by the DSN of the month. */
    public function testASickLeaveOfTheHotel(): void
    {
        $dossier = $this->yearTemplate('hautes-fourmes');
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier): void {
            $leave = $this->report($dossier, SocialFilingNature::SickLeave, 'H06', ['firstDay' => '2026-09-08', 'lastWorkedOn' => '2026-09-07', 'expectedEnd' => '2026-09-30', 'noticedOn' => '2026-09-08']);
            self::assertFollowsTheNorm($leave, SocialFilingNature::SickLeave, 'leave');
            $this->assertRepeated($dossier, '2026-09-30', 'S21.G00.60', ['002' => '07092026']);
        });
    }

    /**
     * A whole month without pay (step 9E.R1a), P10's July: the contract is suspended, reason 501, from the 1st to the 31st (cahier technique
     * P26V01, S21.G00.65); her pay is declared at zero, and the bases the payslip does not print are said.
     */
    public function testAMonthWithoutPay(): void
    {
        $dossier = $this->yearTemplate('panier-des-sucs');
        self::getContainer()->get(DossierContext::class)->within($dossier, function () use ($dossier): void {
            $file = self::getContainer()->get(NeodesFiles::class)->ofMonth($dossier, self::getContainer()->get(SocialFilings::class)->sheet($dossier, new \DateTimeImmutable('2026-07-01')));
            self::assertNotNull($file);
            $hers = array_values(array_filter($file->blocks, static fn ($block): bool => 'P10' === $block->employee));
            self::assertSame([['001' => '501', '002' => '01072026', '003' => '31072026']], self::values($hers, 'S21.G00.65'));
            self::assertCount(1, self::values($file->blocks, 'S21.G00.65'));
            self::assertSame([], self::values($hers, 'S21.G00.78'));
            self::assertSame('0.00', self::values($hers, 'S21.G00.51')[0]['013']);
            self::assertSame([['Marcon Sylvie']], array_values(array_map(static fn ($omission): array => $omission->names, array_filter($file->omissions, static fn ($omission): bool => ['S21.G00.78'] === $omission->rubrics))));
        });
    }

    /** @param array<string, string> $expected */
    private function assertRepeated(Dossier $dossier, string $day, string $block, array $expected): void
    {
        $file = self::getContainer()->get(NeodesFiles::class)->ofMonth($dossier, self::getContainer()->get(SocialFilings::class)->sheet($dossier, new \DateTimeImmutable(substr($day, 0, 7).'-01')));
        self::assertNotNull($file);
        self::assertFollowsTheNorm($file, SocialFilingNature::Monthly, $day);
        self::assertNotSame([], array_filter(self::values($file->blocks, $block), static fn (array $values): bool => [] === array_diff_assoc($expected, $values)));
    }

    /** @param array<string, string> $values */
    private function report(Dossier $dossier, SocialFilingNature $nature, string $employee, array $values, string $leave = ''): NeodesFile
    {
        $draft = new EventDraft($nature, $employee, $leave);
        $draft->values = $values;
        $outcome = self::getContainer()->get(SocialFilings::class)->report($dossier, $draft, null, 'test');

        return self::getContainer()->get(NeodesFiles::class)->ofFiling($outcome->filing ?? throw new \LogicException($outcome->refusal.implode(' ', $draft->errors)));
    }

    private static function assertAgreesWithThePayslips(MonthlyFilingContent $content, NeodesFile $file, string $period): void
    {
        foreach ($content->individuals as $individual) {
            $what = $period.' '.$individual->number;
            $payslip = $individual->pay->payslip();
            $totals = $payslip->totals;
            $blocks = array_values(array_filter($file->blocks, static fn (NeodesBlock $block): bool => $block->employee === $individual->number));
            self::assertNotSame([], $blocks, $what);
            $paid = self::values($blocks, 'S21.G00.50');
            self::assertCount(1, $paid, $what);
            self::assertTrue(Money::euros($paid[0]['002'])->equals($totals->netTaxable), $what);
            // The norm's « montant net versé » is not the payslip's net to pay: the net taxable, less the CSG and CRDS not deductible and the employer's health share.
            $lines = static fn (PayslipLine $line, bool $employer): int => array_sum(array_map(static fn (PayslipRow $row): int => $line !== $row->line ? 0 : (int) ($employer ? $row->employerAmount?->cents : $row->employeeAmount->cents), $payslip->rows));
            self::assertSame($totals->netTaxable->isZero() ? $payslip->gross->minus($totals->employeeContributions)->cents : $totals->netTaxable->cents - $lines(PayslipLine::CsgCrdsNonDeductible, false) - $lines(PayslipLine::ComplementaryHealth, true), Money::euros($paid[0]['004'])->cents, $what);
            self::assertTrue(Money::euros($paid[0]['009'])->equals($totals->withholdingTax), $what);
            // The norm's own check: the tax is the amount times the rate, within a euro.
            self::assertLessThanOrEqual(100, abs(Money::euros($paid[0]['009'])->cents - (int) round((float) $paid[0]['013'] * (float) $paid[0]['006'])), $what);
            $amounts = [];
            foreach (self::values($blocks, 'S21.G00.51') as $block) {
                $amounts[$block['011']][] = Money::euros($block['013'])->cents;
            }
            self::assertSame([$payslip->gross->cents], $amounts['001'], $what);
            self::assertCount(1, $amounts['002'], $what);
            self::assertCount(1, $amounts['010'], $what);
            $hours = self::values($blocks, 'S21.G00.53');
            self::assertSame(\count($hours) < 2, isset($amounts['003']), $what.': no restored salary beside an absence.');
            $types = array_column(self::values($blocks, 'S21.G00.52'), '001');
            self::assertSame(array_unique($types), $types, $what);
            $net = array_column(self::values($blocks, 'S21.G00.58'), '004', '003');
            self::assertSame($totals->netSocial->cents, Money::euros($net['03'])->cents, $what);
            // An apprentice's payslip carries no CSG: its base is not written either. A month without pay has no contribution, hence no base.
            $csg = array_filter($content->items, static fn (FiledItem $item): bool => PayrollBase::CsgBase === $item->base && array_any($payslip->rows, static fn (PayslipRow $row): bool => $row->code === $item->code));
            $bases = $payslip->gross->isZero() ? [] : ([] === $csg ? ['02', '03', '07'] : ['02', '03', '04', '07']);
            self::assertSame($bases, array_column(self::values($blocks, 'S21.G00.78'), '001'), $what);
        }
    }

    /**
     * @param list<NeodesBlock> $blocks
     *
     * @return list<array<string, string>>
     */
    private static function values(array $blocks, string $name): array
    {
        $values = [];
        foreach ($blocks as $block) {
            if ($block->block === $name) {
                $values[] = array_combine(array_map(static fn (NeodesLine $line): string => substr($line->rubric, -3), $block->lines), array_map(static fn (NeodesLine $line): string => $line->written, $block->lines));
            }
        }

        return $values;
    }

    private function yearTemplate(?string $case): Dossier
    {
        self::bootKernel();
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        self::getContainer()->get(RegulatorySync::class)->run($at);
        $installer = self::getContainer()->get(DemoInstaller::class);
        if (null !== $case) {
            $installer = $installer->from(self::getContainer()->get(DossierCases::class)->find($case) ?? throw new \LogicException('The case is there.'));
        }
        $installer->installYearTemplate('test', $at);

        return $installer->findYearTemplate() ?? throw new \LogicException('The year template is installed.');
    }
}
