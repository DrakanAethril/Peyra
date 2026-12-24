<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Tax\VatFiling;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Repository\Tax\VatFilingRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Inventory\Stock\StockLine;
use App\Service\Inventory\Stock\StockReader;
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
use App\Tests\Support\FilesDecemberVat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The second template of the case `fixtures/cases/panier-des-sucs/` (step 9E.C): April to December 2026 in the books at 31/12, before the
 * inventory, which the test replays. Every gap to the prepared figures is told where it is asserted, and in the case's INSTALLATION.md.
 */
final class PanierDesSucsYearTest extends KernelTestCase
{
    use FilesDecemberVat;

    private Dossier $dossier;

    public function testTheWholeYearHoldsTogether(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-24 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-24 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'panier-des-sucs']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Le Panier des Sucs, exercice 2026' === $template->getLibraryTitle()) {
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
            $this->checkTheTreasury();
            // year.yaml's `stock`: the cards of the families follow the counts of April to November, worth what the books hold.
            $stock = array_sum(array_map(static fn (StockLine $line): int => $line->position->value->cents, $container->get(StockReader::class)->state($this->dossier, $this->dossier->getDossierDate())));
            self::assertSame([9_960_000, 9_960_000], [$this->balance('370000'), $stock]);
            $statements = $container->get(BankStatementRepository::class)->findBy([]);
            self::assertCount(24, $statements);
            self::assertSame([], array_filter($statements, static fn ($statement): bool => !$statement->isReconciled()));
            // Settled: the cabinets' supplier, the dividends and what was withheld from them, the transfers between the two banks, the
            // salaries of the year, the cooperative's discount of 2025.
            foreach (['404000', '457000', '442200', '442300', '580000', '421000', '120000', '409800', '445860'] as $account) {
                self::assertSame(0, $this->balance($account), $account);
            }
        });

        $this->closeTheYear();
    }

    /**
     * Filed from January to November with no gap to the books, at three rates. The case's own up to the VAT on the vouchers' commission, which
     * the books take on the refund, the month after; the cabinets of May make a credit until the end of the year.
     */
    private function checkTheVatReturns(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $states = $due = $credits = [];
        foreach ($returns->periods($this->dossier) as $row) {
            $states[] = $row['state'];
            $bench = $returns->workbench($this->dossier, $row['period']);
            $turnover = $bench->checks($bench->computation->values)[0];
            self::assertTrue($turnover->isOk(), $row['period']->label().' : une déclaration juste se cadre.');
            self::assertSame([], $bench->doubts(), $row['period']->label().' : rien à vérifier dans une année juste.');
            $credits[] = $bench->computation->values['27']?->tax ?? 0;
            if (VatReturnState::Filed !== $row['state']) {
                continue;
            }
            $due[] = $row['due'];
            foreach ($bench->checks($bench->declared()) as $check) {
                self::assertSame([0, 0], [$check->typed, $check->unread], $row['period']->label().' : '.$check->label);
            }
        }
        self::assertSame([...array_fill(0, 11, VatReturnState::Filed), VatReturnState::ToPrepare], $states);
        self::assertSame([2_844, 1_661, 3_274, 2_017, 0, 0, 0, 0, 0, 0, 0], $due);
        self::assertSame([0, 0, 0, 0, 16_817, 14_350, 12_225, 9_789, 7_682, 5_771, 3_909, 256], $credits);
        $late = array_filter(self::getContainer()->get(VatFilingRepository::class)->findBy(['dossier' => $this->dossier]), static fn (VatFiling $filing): bool => $filing->isLate() || $filing->getPaidOn() > $filing->getDueOn());
        self::assertSame([], array_map(static fn (VatFiling $filing): string => $filing->getNumber(), $late));
    }

    /** Thirteen months closed, every payslip validated, no control in fault, the branch's minimum read on each but the month without pay. */
    private function checkThePayroll(): void
    {
        $container = self::getContainer();
        self::assertCount(13, $container->get(PayrollMonthClosureRepository::class)->findBy([]));
        $book = $container->get(PayslipBook::class);
        $plan = $book->plan($this->dossier);
        $count = 0;
        $bonus = 0;
        $gross = $net = $taken = [];
        foreach ($container->get(EmployeeRepository::class)->findBy(['dossier' => $this->dossier], ['registrationNumber' => 'ASC']) as $employee) {
            $number = $employee->getRegistrationNumber();
            $days = 0.0;
            foreach ($container->get(MonthlyPayslipRepository::class)->findOfEmployee($employee) as $payslip) {
                ++$count;
                $month = $payslip->getMonth()->format('Y-m');
                $at = $number.' '.$month;
                self::assertTrue($payslip->isValidated(), $at);
                $result = $book->resultOf($payslip)['payslip'];
                $gross[$month] = ($gross[$month] ?? 0) + $result->gross->cents;
                $net[$month] = ($net[$month] ?? 0) + $result->totals->netPay->cents;
                $elements = PayslipElements::fromArray($payslip->getElements());
                if (null !== $elements->paidLeave && $month > '2025-12') {
                    $days += $elements->paidLeave->daysTaken->toBigDecimal()->toFloat();
                }
                $check = $book->entryCheck($employee, $payslip->getMonth(), $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result, $plan, null);
                $minimum = 0;
                foreach ($book->controls($employee, $payslip->getMonth(), $elements, $result, $check)->items as $item) {
                    self::assertNotSame(PayslipControls::FAULT, $item['tone'], $at.' : '.$item['text']);
                    if (str_contains($item['text'], 'minimum') || str_contains($item['text'], 'SMIC')) {
                        ++$minimum;
                    }
                }
                'P10 2026-07' === $at ? self::assertSame(0, $result->gross->cents, $at) : self::assertGreaterThan(0, $minimum, $at);
                $bonus += '2026-12' === $month ? $result->row('1030')?->employeeAmount->cents ?? 0 : 0;
            }
            $taken[$number] = $days;
        }
        ksort($gross);
        ksort($net);
        self::assertSame(166, $count);
        // The amounts prepared, to the cent: 308 751,85 of gross in 2026.
        self::assertSame([
            '2025-12' => 4_275_537, '2026-01' => 2_351_566, '2026-02' => 2_351_566, '2026-03' => 2_478_590, '2026-04' => 2_396_304, '2026-05' => 2_366_380, '2026-06' => 2_637_809,
            '2026-07' => 2_342_041, '2026-08' => 2_553_909, '2026-09' => 2_369_821, '2026-10' => 2_383_199, '2026-11' => 2_375_796, '2026-12' => 4_268_204,
        ], $gross);
        self::assertSame([
            '2025-12' => 3_280_594, '2026-01' => 1_788_402, '2026-02' => 1_788_402, '2026-03' => 1_885_772, '2026-04' => 1_821_727, '2026-05' => 1_798_415, '2026-06' => 2_010_144,
            '2026-07' => 1_787_596, '2026-08' => 1_945_865, '2026-09' => 1_807_422, '2026-10' => 1_817_850, '2026-11' => 1_812_152, '2026-12' => 3_284_953,
        ], $net);
        // The December bonus: a month's salary and break, a twelfth of the year for P10; nothing for P01, P09 and P12.
        self::assertSame(1_820_557, $bonus);
        // Twenty-nine working days of leave in the calendar year; the apprentice's first summer, P14 gone in June, the three newcomers.
        $all = array_fill_keys(['P02', 'P03', 'P04', 'P05', 'P06', 'P07', 'P08', 'P10', 'P11'], 29.0);
        $some = ['P01' => 0.0, 'P09' => 0.0, 'P12' => 0.0, 'P13' => 17.0, 'P14' => 6.0, 'P15' => 0.0] + $all;
        ksort($some);
        self::assertSame($some, $taken);
    }

    /**
     * Payslips the case's own script gives to the cent, which reads neither the engine nor its results: gross, employee and employer
     * contributions, net social, net taxable, tax, net paid, employer's cost. P01: the manager paid by the day; P06: his sick leave
     * from 13/04 to 05/06; P10: her July without pay, then her bonus of a twelfth; P13: the apprentice; P14: resigned; P15: the
     * summer's replacement; P12: eight hours a Saturday; P08: thirteen additional hours at 10 %, three at 25 %.
     */
    private function checkTheRecalculatedPayslips(): void
    {
        $expected = [
            ['P01', '2026-01-01', ['3600.00', '788.16', '1468.52', '2811.84', '2945.82', '217.99', '2593.85', '5068.52']],
            ['P08', '2026-01-01', ['1654.38', '381.23', '189.00', '1273.15', '1350.28', '10.80', '1262.35', '1843.38']],
            ['P06', '2026-04-01', ['1048.94', '253.35', '123.52', '795.59', '855.41', '10.26', '785.33', '1172.46']],
            ['P06', '2026-05-01', ['749.70', '190.16', '97.23', '559.54', '610.81', '7.33', '552.21', '846.93']],
            ['P06', '2026-06-01', ['1729.65', '397.11', '219.54', '1332.54', '1411.82', '16.94', '1315.60', '1949.19']],
            ['P14', '2026-06-01', ['3455.73', '761.68', '2260.84', '2694.05', '2822.66', '39.52', '2654.53', '5716.57']],
            ['P10', '2026-07-01', ['0.00', '0.00', '0.00', '0.00', '0.00', '0.00', '0.00', '0.00']],
            ['P13', '2026-08-01', ['842.94', '0.00', '32.50', '842.94', '0.00', '0.00', '842.94', '875.44']],
            ['P15', '2026-08-01', ['2386.05', '497.25', '812.04', '1888.80', '1956.78', '56.75', '1832.05', '3198.09']],
            ['P12', '2026-09-01', ['388.34', '80.93', '44.74', '307.41', '318.48', '0.00', '307.41', '433.08']],
            ['P03', '2026-12-01', ['4538.82', '974.82', '2297.62', '3564.00', '3595.13', '129.42', '3434.58', '6836.44']],
            ['P08', '2026-12-01', ['3652.94', '777.58', '1857.05', '2875.36', '2797.78', '22.38', '2852.98', '5509.99']],
            ['P10', '2026-12-01', ['3227.89', '713.55', '1652.34', '2514.34', '2636.44', '13.18', '2501.16', '4880.23']],
            ['P13', '2026-12-01', ['2015.78', '228.03', '84.48', '1787.75', '0.00', '0.00', '1787.75', '2100.26']],
        ];
        foreach ($expected as [$number, $month, $figures]) {
            $payslip = $this->frozen($number, $month);
            $totals = $payslip->totals;
            self::assertSame($figures, array_map(
                static fn (Money $amount): string => (string) $amount->toDecimal(),
                [$payslip->gross, $totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay, $totals->employerCost],
            ), $number.' '.$month);
        }
    }

    /** The two banks and the till at 31/12, and their lowest day: never overdrawn. */
    private function checkTheTreasury(): void
    {
        $days = [];
        foreach (self::getContainer()->get(EntryRepository::class)->findBy([]) as $entry) {
            foreach ($entry->getLines() as $line) {
                $number = $line->getAccount()->getNumber();
                if ('2026' === $entry->getEntryDate()->format('Y') && \in_array($number, ['512100', '512200', '530000'], true)) {
                    $day = $entry->getEntryDate()->format('Y-m-d');
                    $days[$number][$day] = ($days[$number][$day] ?? 0) + $line->getDebit()->cents - $line->getCredit()->cents;
                }
            }
        }
        $lowest = [];
        foreach ($days as $number => $moves) {
            ksort($moves);
            $balance = 0;
            $lows = [];
            foreach ($moves as $day => $move) {
                $balance += $move;
                $lows[$day] = $balance;
            }
            $lowest[$number] = [min($lows), array_search(min($lows), $lows, true), $balance];
        }
        ksort($lowest);
        // The case aims at 147 269,87 and 11 319,17: INSTALLATION.md, « Les banques ».
        self::assertSame([
            '512100' => [66_030, '2026-01-15', 12_689_181],
            '512200' => [841_393, '2026-08-31', 1_115_417],
            '530000' => [150_000, '2026-01-05', 912_343],
        ], $lowest);
    }

    /**
     * The inventory of inventory.yaml replayed on the template, which stays before it. The case prepared 50 221,03 before tax, 8 305,26 of
     * tax and 41 915,77. It left out the waste collection of December (420,00), the commission on January's vouchers (338,69) and the
     * interest accrued on the two loans (172,43): 49 289,91. Tax: 42 500 at 15 % and 6 790 at 25 %, 8 072,50, 8 073.
     */
    private function closeTheYear(): void
    {
        $container = self::getContainer();
        $teacher = new User('uid:superette', 'prof.superette', 'Prof Superette', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], new \DateTimeImmutable('2026-12-24 08:00'));
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($teacher);
        $entityManager->flush();
        $container->get(DossierContext::class)->within($this->dossier, function () use ($teacher): void {
            $container = self::getContainer();
            $container->get(AnswerGestures::class)->play($this->dossier, ['dotations', 'inventory', 'corporate_tax', 'validate'], $teacher, new \DateTimeImmutable('2026-12-24 10:10'), 'inventaire du cas');

            $expected = [
                '370000' => 9_718_000, '397000' => -246_000, '409800' => 1_290_901, '409600' => 52_200, '486000' => 607_500, '408100' => -573_295, '428200' => -2_219_685,
                '438200' => -415_081, '445860' => -7_661, '168800' => -17_243, '444000' => -42_300, '164100' => -399_187, '164200' => -8_333_442, '681110' => 280_000, '681120' => 4_404_131, '695000' => 807_300,
            ];
            self::assertSame($expected, array_combine(array_keys($expected), array_map($this->balance(...), array_map(strval(...), array_keys($expected)))));
            $report = $container->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated)->report();
            self::assertTrue($report->isBalanced(), 'Le bilan s’équilibre après inventaire.');

            $corporate = $container->get(CorporateTaxReturns::class);
            // A new request reads the books again: the tax's workbench is memoised within one.
            $corporate->reset();
            $exercise = $corporate->exercise($this->dossier) ?? throw new \LogicException('2026');
            $tax = $corporate->workbench($this->dossier, $exercise, false) ?? throw new \LogicException('2026');
            self::assertSame([], $tax->gaps(), 'La 2058-A reprend les livres, l’impôt passé.');
            $liasse = $container->get(Liasses::class)->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The liasse of 2026.');
            foreach ($liasse->checks as $check) {
                self::assertTrue($check->holds(), $check->rule->label.' : '.$check->gap());
            }
            self::assertSame(4_121_691, $report->netResult()->amount->cents);
            self::assertSame([49_290, 42_500, 8_073], [$tax->result->value('XN'), $tax->tax->reducedBase, $tax->tax->tax]);
            $this->fileDecemberUnderBlockingControls($this->dossier);
        });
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
