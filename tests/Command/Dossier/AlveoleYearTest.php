<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Entity\Sales\SalesSequence;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Finance\FinancialAnalysisRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The second template of the case `fixtures/cases/alveole/` (steps 9C.6 and 9C.7): April to December 2026 in the books at 31/12,
 * before the inventory, which the test replays. The VAT is the case's own; the payslips below were recalculated by hand from the texts, and the bank
 * balances' gaps to the prepared figures are explained in the case's LISEZ-MOI.
 */
final class AlveoleYearTest extends KernelTestCase
{
    private Dossier $dossier;

    public function testTheWholeYearHoldsTogether(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-22 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'alveole']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Alvéole Ingénierie, exercice 2026' === $template->getLibraryTitle()) {
                $this->dossier = $template;
            }
        }
        self::assertSame('2026-12-31', $this->dossier->getDossierDate()->format('Y-m-d'));
        self::assertSame(TemplateLevel::Second, $this->dossier->getLibraryLevel());

        $container->get(DossierContext::class)->within($this->dossier, function (): void {
            $container = self::getContainer();
            self::assertSame([], $container->get(EntryRepository::class)->findDrafts(), 'Tout est validé au 31/12.');
            self::assertTrue($container->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated)->report()->isBalanced(), 'Le bilan s’équilibre.');
            $this->checkTheVatReturns();
            $this->checkThePayroll();
            $this->checkTheRecalculatedPayslips();
            $this->checkTheInvoiceOfMarch();

            // The case targets 216 348,76 and 19 827,56 for the banks, 70 564,56 for the suppliers.
            self::assertSame(21_308_658, $this->balance('512100'));
            self::assertSame(1_962_956, $this->balance('512200'));
            self::assertSame(-6_512_856, $this->balance('401000'));
            self::assertSame([12_380_000, 3_484_500, -2_535_750], [$this->balance('411000'), $this->balance('411700'), $this->balance('445800')]);
            // Settled: the supplier of assets, the buyer of the camera, the dividends and what was withheld from them, the
            // transfers between the two banks, the first loan.
            foreach (['404000', '462000', '457000', '442200', '442300', '580000', '164100', '421000'] as $account) {
                self::assertSame(0, $this->balance($account), $account);
            }
            // The leased vans over the whole year (year.yaml), not over the quarter of financial_analysis.yaml.
            $retreatments = $container->get(FinancialAnalysisRepository::class)->findOf($this->dossier)?->getRetreatments() ?? [];
            self::assertSame([792_000, 3_960_000, 1_980_000], [$retreatments['leaseDepreciation'] ?? null, $retreatments['leaseOrigin'] ?? null, $retreatments['leaseAccumulated'] ?? null]);
            $statements = $container->get(BankStatementRepository::class)->findBy([]);
            self::assertCount(24, $statements);
            self::assertSame([], array_filter($statements, static fn ($statement): bool => !$statement->isReconciled()));
        });

        $this->closeTheYear();
    }

    /**
     * Step 9C.7, the inventory of inventory.yaml and year.yaml replayed on the template, which stays before it. Recalculated
     * from the raw entry lines and the texts, without the engine: 183 362,16 before inventory; depreciation -37 390,00
     * (38 020,00 less the camera's 630,00, already posted), work in progress +7 000,00, invoiced in advance -14 000,00,
     * licence +5 400,00, electricity -650,00, dispute +6 000,00, doubtful debtor -2 500,00, leave -25 934,13, its holiday
     * bonus -2 593,41, their charges -13 265,31, accrued interest -99,48 (25 days of 30): 105 329,83. Tax on 105 330 at 25 %
     * alone, the capital closing the SMEs' rate: 26 332,50, 26 333. The case prepared 106 493,15 before tax: the gap is
     * told in its LISEZ-MOI.
     */
    private function closeTheYear(): void
    {
        $container = self::getContainer();
        $teacher = new User('uid:cabinet', 'prof.cabinet', 'Prof Cabinet', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], new \DateTimeImmutable('2026-12-22 08:00'));
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($teacher);
        $entityManager->flush();
        $container->get(DossierContext::class)->within($this->dossier, function () use ($teacher): void {
            $container = self::getContainer();
            $container->get(AnswerGestures::class)->play($this->dossier, ['dotations', 'inventory', 'corporate_tax', 'validate'], $teacher, new \DateTimeImmutable('2026-12-22 10:10'), 'inventaire du cas');

            $expected = [
                '345000' => 5_978_000, '486000' => 540_000, '487000' => -1_400_000, '151100' => -1_200_000, '416000' => 600_000,
                '491000' => -250_000, '408100' => -78_000, '428200' => -2_852_754, '438200' => -1_326_531, '444000' => -233_300,
            ];
            self::assertSame($expected, array_combine(array_keys($expected), array_map($this->balance(...), array_map(strval(...), array_keys($expected)))));
            self::assertSame(3_802_000, $this->balance('681110') + $this->balance('681120'));

            $report = $container->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated)->report();
            self::assertTrue($report->isBalanced(), 'Le bilan s’équilibre après inventaire.');
            self::assertSame(7_899_683, $report->netResult()->amount->cents);

            $corporate = $container->get(CorporateTaxReturns::class);
            // A new request reads the books again: the tax's workbench is memoised within one.
            $corporate->reset();
            $exercise = $corporate->exercise($this->dossier) ?? throw new \LogicException('2026');
            $tax = $corporate->workbench($this->dossier, $exercise, false) ?? throw new \LogicException('2026');
            self::assertSame([105_330, 0, 26_333], [$tax->result->value('XN'), $tax->tax->reducedBase, $tax->tax->tax]);
            self::assertSame([], $tax->gaps(), 'La 2058-A reprend les livres, l’impôt passé.');
            $liasse = $container->get(Liasses::class)->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The liasse of 2026.');
            foreach ($liasse->checks as $check) {
                self::assertTrue($check->holds(), $check->rule->label.' : '.$check->gap());
            }
        });
    }

    /**
     * Filed from January to November with no gap to the books (the turnover line apart: VAT on receipts declares what was
     * collected, not the accounts 70); Geneva and Turin on line E2 of the month they are invoiced, Turin alone on the DES.
     */
    private function checkTheVatReturns(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $states = $due = $abroad = [];
        foreach ($returns->periods($this->dossier) as $row) {
            $states[] = $row['state'];
            if (VatReturnState::Filed !== $row['state']) {
                continue;
            }
            $due[] = $row['due'];
            $bench = $returns->workbench($this->dossier, $row['period']);
            $abroad[] = ($bench->computation->values['E2'] ?? null)?->toArray()['base'] ?? 0;
            foreach ($bench->checks($bench->declared()) as $check) {
                if (!str_starts_with($check->label, 'Chiffre d’affaires') && !str_starts_with($check->label, 'Chiffre d\'affaires')) {
                    self::assertSame(0, $check->typed + $check->unread, $row['period']->label().' : '.$check->label);
                }
            }
        }
        self::assertSame([...array_fill(0, 11, VatReturnState::Filed), VatReturnState::ToPrepare], $states);
        self::assertSame([9_270, 9_998, 8_953, 2_657, 15_235, 15_255, 16_349, 15_219, 15_209, 11_208, 10_872], $due);
        self::assertSame([15_000, 0, 0, 8_500, 6_500, 0, 8_500, 0, 6_500, 8_500, 0], $abroad);
        $declared = [];
        foreach ($returns->servicesDeclaration($this->dossier) as $month) {
            $declared[$month->month->format('Y-m')] = $month->total;
        }
        ksort($declared);
        self::assertSame(['2026-01' => 650_000, '2026-05' => 650_000, '2026-09' => 650_000, '2026-12' => 650_000], $declared);
    }

    /** Thirteen months closed, every payslip validated, no control in fault, the branch's minimum read on each. */
    private function checkThePayroll(): void
    {
        $container = self::getContainer();
        self::assertCount(13, $container->get(PayrollMonthClosureRepository::class)->findBy([]));
        $book = $container->get(PayslipBook::class);
        $plan = $book->plan($this->dossier);
        $count = 0;
        $taken = [];
        foreach ($container->get(EmployeeRepository::class)->findBy(['dossier' => $this->dossier], ['registrationNumber' => 'ASC']) as $employee) {
            $days = [];
            foreach ($container->get(MonthlyPayslipRepository::class)->findOfEmployee($employee) as $payslip) {
                ++$count;
                $at = $employee->getRegistrationNumber().' '.$payslip->getMonth()->format('Y-m');
                self::assertTrue($payslip->isValidated(), $at);
                $result = $book->resultOf($payslip)['payslip'];
                $elements = PayslipElements::fromArray($payslip->getElements());
                self::assertSame(AbsenceMethod::RealHours, $elements->absenceMethod, $at);
                if (null !== $elements->paidLeave && $payslip->getMonth()->format('Y') > '2025') {
                    $days[$payslip->getMonth()->format('Y-m')] = (string) $elements->paidLeave->daysTaken->toBigDecimal()->strippedOfTrailingZeros();
                }
                $check = $book->entryCheck($employee, $payslip->getMonth(), $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result, $plan, null);
                $minimum = 0;
                foreach ($book->controls($employee, $payslip->getMonth(), $elements, $result, $check)->items as $item) {
                    self::assertNotSame(PayslipControls::FAULT, $item['tone'], $at.' : '.$item['text']);
                    $minimum += (int) (str_contains($item['text'], 'minimum') || str_contains($item['text'], 'SMIC'));
                }
                self::assertGreaterThan(0, $minimum, $at);
            }
            ksort($days);
            $taken[$employee->getRegistrationNumber()] = implode('+', $days);
        }
        self::assertSame(167, $count);
        // A week in July, the closure of August, that of December; A06 and A12 take December's on the period still running.
        $all = '6+17+6';
        self::assertSame(['A01' => $all, 'A02' => $all, 'A03' => $all, 'A04' => $all, 'A05' => $all, 'A06' => '6', 'A07' => $all, 'A08' => $all, 'A09' => $all, 'A10' => $all, 'A11' => $all, 'A12' => '17+6', 'A13' => $all, 'A14' => ''], $taken);
        // The third year of the apprentice carries its own classification.
        $apprentice = $container->get(EmployeeRepository::class)->findOneByNumber($this->dossier, 'A13') ?? throw new \LogicException('A13');
        self::assertStringContainsString('80 %', $apprentice->termsAt(new \DateTimeImmutable('2026-09-30'))->getClassification());
        self::assertStringNotContainsString('80 %', $apprentice->termsAt(new \DateTimeImmutable('2026-08-31'))->getClassification());
        // Modality 3 (days, no overtime) and modality 2 stay without any in the month of the contest.
        foreach (['A01', 'A02', 'A14'] as $number) {
            self::assertNull($this->frozen($number, '2026-04-01')->row('1100'), $number);
        }
    }

    /**
     * Six payslips recalculated from the texts by a script written for the check, which reads neither the engine nor the prepared
     * data. Gross, employee and employer contributions, net social, net taxable, tax, net paid: to the cent.
     *
     * A14, June: one day (136,67), thirty days left at the tenth of 49 388,85 (above 4 730,67 kept), a tenth of it as holiday
     * bonus; a ceiling of one day regularised over the year. A03, August: 105 h of 147 h kept, above the tenth (2 756,92).
     * A13: the apprentice exempt up to 79 % of the SMIC, 80 % of 2 135,00 from 01/09. A09: daily allowances of 6 683,14 / 91,25 / 2
     * = 36,62, October capped to the usual net (1 652,97), November at 100 %, 90 % (legal) then 80 %.
     */
    private function checkTheRecalculatedPayslips(): void
    {
        $expected = [
            ['A14', '2026-06-01', ['5569.45', '1183.03', '2753.59', '4386.42', '4586.86', '371.54', '4014.88']],
            ['A03', '2026-08-01', ['4339.29', '969.18', '1897.46', '3370.11', '3533.62', '261.49', '3108.62']],
            ['A13', '2026-08-01', ['1715.63', '33.05', '82.49', '1682.58', '0.00', '0.00', '1682.58']],
            ['A13', '2026-09-01', ['1708.00', '32.16', '82.09', '1675.84', '0.00', '0.00', '1675.84']],
            ['A09', '2026-10-01', ['1108.99', '276.02', '244.84', '832.97', '902.80', '26.18', '806.79']],
            ['A09', '2026-11-01', ['1577.19', '375.41', '334.10', '1201.78', '1285.02', '37.27', '1164.51']],
        ];
        foreach ($expected as [$number, $month, $figures]) {
            $payslip = $this->frozen($number, $month);
            $totals = $payslip->totals;
            self::assertSame($figures, array_map(
                static fn (Money $amount): string => (string) $amount->toDecimal(),
                [$payslip->gross, $totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay],
            ), $number.' '.$month);
        }
        // The branch's rates before and after 01/07 (amendment n° 8).
        self::assertSame(['0.296', '0.34'], array_map(fn (string $month): string => (string) $this->frozen('A03', $month)->row('2052')?->employeeRate, ['2026-06-01', '2026-07-01']));
    }

    /** The situation sales.yaml prepares: the entry year_2026.yaml writes under its number is its own, the numbering goes on. */
    private function checkTheInvoiceOfMarch(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $invoice = $manager->getRepository(SalesDocument::class)->findOneBy(['dossier' => $this->dossier, 'number' => 'FV-2026-0057']) ?? throw new \LogicException('FV-2026-0057');
        self::assertSame('FV-2026-0057', $invoice->getEntry()?->getDocument());
        self::assertSame($invoice->getEntry()->totalDebit()->cents, $invoice->getTotals()->includingTax->cents);
        $sequence = $manager->getRepository(SalesSequence::class)->findOneBy(['dossier' => $this->dossier, 'type' => SalesDocumentType::Invoice, 'year' => 2026]) ?? throw new \LogicException('2026');
        self::assertSame(238, $sequence->getLastNumber());
    }

    private function frozen(string $number, string $month): Payslip
    {
        $employee = self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($this->dossier, $number) ?? throw new \LogicException($number);
        $payslip = self::getContainer()->get(PayslipBook::class)->payslipOf($employee, new \DateTimeImmutable($month)) ?? throw new \LogicException($number.' '.$month);

        return PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
    }

    /** An account's balance in cents (debit positive) at 31/12/2026, validated entries. */
    private function balance(string $number): int
    {
        $account = self::getContainer()->get(AccountRepository::class)->findOneByNumber($this->dossier, $number) ?? throw new \LogicException($number);
        $totals = self::getContainer()->get(LedgerReader::class)->accountTotals($this->dossier, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), EntryScope::Validated);

        return ($totals[(int) $account->getId()] ?? null)?->balance()->cents ?? 0;
    }
}
