<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Entity\Sales\TillReport;
use App\Entity\Tax\VatFiling;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Analytics\BudgetRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Repository\Tax\VatFilingRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Analytics\Budgets\BudgetReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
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
 * The second template of the case `fixtures/cases/hautes-fourmes/` (step 9D.A): April to December 2026 in the books at 31/12, before the
 * inventory, which the test replays. Every gap to the prepared figures is told in the case's LISEZ-MOI.
 */
final class HautesFourmesYearTest extends KernelTestCase
{
    use FilesDecemberVat;

    private Dossier $dossier;

    public function testTheWholeYearHoldsTogether(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-24 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-24 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'hautes-fourmes']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Auberge des Hautes-Fourmes, exercice 2026' === $template->getLibraryTitle()) {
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
            $this->checkTheBudget();
            // year.yaml's `stock`: the cards of the articles follow the counts of April to November, worth what the books hold.
            $stock = array_sum(array_map(static fn (StockLine $line): int => $line->position->value->cents, $container->get(StockReader::class)->state($this->dossier, $this->dossier->getDossierDate())));
            self::assertSame($this->balance('310000') + $this->balance('370000'), $stock);
            $statements = $container->get(BankStatementRepository::class)->findBy([]);
            self::assertCount(24, $statements);
            self::assertSame([], array_filter($statements, static fn ($statement): bool => !$statement->isReconciled()));
            $this->checkTheElectronicInvoicing();
            // Settled: the renovation's supplier, the dividends and what was withheld from them, the transfers between the two banks,
            // the withholding tax and the salaries of the year.
            foreach (['404000', '457000', '442200', '442300', '580000', '421000', '231800', '120000'] as $account) {
                self::assertSame(0, $this->balance($account), $account);
            }
        });

        $this->closeTheYear();
    }

    /**
     * Step 9D.B: from 01/09, nine invoices and three deposit invoices, each worth its entry, and a till read day by day. By hand, November's
     * first ten days: 10 168,00 at 10 % (VAT 1 016,80) and 1 710,00 at 20 % (342,00), services; 172,00 at 5,5 % (9,46), goods; the 76,00
     * of tourist tax collected are in no line.
     */
    private function checkTheElectronicInvoicing(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $platform = $container->get(EInvoicePlatform::class);
        $statuses = $net = [];
        foreach ($entityManager->getRepository(SalesDocument::class)->findBy(['dossier' => $this->dossier], ['number' => 'ASC']) as $document) {
            if ($document->getDate()->format('Y-m-d') < '2026-09-01' || !$document->getType()->isInvoicing()) {
                continue;
            }
            $number = (string) $document->getNumber();
            $booked = $billed = [];
            $owed = 0;
            foreach ($document->getEntry()?->getLines() ?? [] as $line) {
                $account = $line->getAccount()->getNumber();
                $rate = ['445711' => '10', '445712' => '20', '445713' => '5.5'][$account] ?? null;
                if (null !== $rate) {
                    $booked[$rate] = ($booked[$rate] ?? 0) + $line->getCredit()->cents - $line->getDebit()->cents;
                }
                $owed += str_starts_with($account, '411') || str_starts_with($account, '512') ? $line->getDebit()->cents : 0;
            }
            foreach ($document->getTotals()->vatLines as $line) {
                $billed[(string) (float) $line->rate] = $line->vat->cents;
            }
            if ([] !== ($document->getDeposits() ?? [])) {
                $net[$number] = $document->getTotals()->amountDue->cents;
            }
            ksort($booked);
            ksort($billed);
            self::assertSame($booked, $billed, $number.' : la TVA de chaque taux est celle de l’écriture.');
            self::assertSame($owed, $document->getTotals()->includingTax->cents, $number);
            self::assertTrue($document->getDebitsOption(), $number.' : TVA acquittée d’après les débits.');
            self::assertFalse($document->isVatOnReceipts(), $number);
            $einvoice = $platform->ofSalesDocument($document);
            $statuses[$number] = null === $einvoice ? null : $platform->latestOf($einvoice)?->getCode()->value;
        }
        self::assertSame([
            'AR-2026-004' => null, 'AR-2026-005' => 205, 'AR-2026-006' => 204, 'FV-2026-0012' => 205, 'FV-2026-0013' => 205, 'FV-2026-0014' => 205,
            'FV-2026-0015' => 205, 'FV-2026-0016' => 204, 'FV-2026-0017' => 205, 'FV-2026-0018' => null, 'FV-2026-0019' => null, 'FV-2026-0020' => 210,
        ], $statuses);
        // What is left to pay once the 30 % already billed at two rates are taken off: 6 292,80 - 1 887,84, and so on.
        self::assertSame(['FV-2026-0012' => 440_496, 'FV-2026-0018' => 350_700, 'FV-2026-0019' => 352_618], $net);
        $public = $platform->issued($this->dossier, 'FV-2026-0016') ?? throw new \LogicException('0016');
        self::assertSame('Engagement 2026-0418', CiiInvoiceReader::read($public->getXml())->buyerOrderReference);
        $refused = $platform->issued($this->dossier, 'FV-2026-0020') ?? throw new \LogicException('0020');
        self::assertSame(['CMD_EJ_ERR', true], [$platform->latestOf($refused)?->getReasonCode(), $platform->awaitsCancellation($refused)]);

        // Nothing to transmit of the payments: the company opted for the debits. Nine periods of transactions filed, 11/10's three days late.
        $filed = $lines = [];
        foreach ($entityManager->getRepository(EReportingFiling::class)->findBy(['dossier' => $this->dossier], ['periodStart' => 'ASC']) as $filing) {
            $start = $filing->getPeriodStart()->format('m-d');
            $filed[] = [$filing->getKind()->value, $start, $filing->isDeposited(), $filing->isLate(), \count($filing->getContent()->international)];
            $lines[$start] = $filing->getContent()->b2c;
        }
        self::assertSame([
            ['transactions', '09-01', true, false, 1], ['transactions', '09-11', true, false, 0], ['transactions', '09-21', true, false, 0],
            ['transactions', '10-01', true, false, 1], ['transactions', '10-11', true, true, 0], ['transactions', '10-21', true, false, 0],
            ['transactions', '11-01', true, false, 1], ['transactions', '11-11', true, false, 0], ['transactions', '11-21', true, false, 0],
        ], $filed);
        $november = [];
        foreach ($lines['11-01'] as $line) {
            $november[$line->category.' '.$line->rate] = [($november[$line->category.' '.$line->rate][0] ?? 0) + $line->base->cents, ($november[$line->category.' '.$line->rate][1] ?? 0) + $line->vat->cents];
        }
        ksort($november);
        self::assertSame(['TLB1 5.5' => [17_200, 946], 'TPS1 10' => [1_016_800, 101_680], 'TPS1 20' => [171_000, 34_200]], $november);

        $filings = $container->get(EReportingFilings::class);
        self::assertTrue($filings->optedForDebits($this->dossier));
        $waiting = [];
        foreach (EReportingKind::cases() as $kind) {
            foreach ($filings->calendar($this->dossier, $kind) as $row) {
                if (null === $row['deposited'] && !$filings->content($this->dossier, $row['period'], [], $kind)->isEmpty()) {
                    $waiting[] = $kind->value.' '.$row['period']->start->format('m-d');
                }
            }
        }
        sort($waiting);
        self::assertSame(['transactions 12-01', 'transactions 12-11', 'transactions 12-21'], $waiting);

        // Every ticket from 01/09 is one day, and the weeks' entries hold the same sales, VAT and tourist tax.
        $tills = $entityManager->getRepository(TillReport::class)->findBy(['dossier' => $this->dossier], ['day' => 'ASC']);
        self::assertCount(122, $tills);
        $entries = [];
        $days = $weeks = ['sales' => 0, 'vat' => 0, 'others' => 0];
        foreach ($tills as $till) {
            foreach ($till->getSales() as $sale) {
                $days['sales'] += $sale['base'];
                $days['vat'] += $sale['vat'];
            }
            $days['others'] += $till->getCollectedForOthers()->cents;
            $entry = $till->getEntry() ?? throw new \LogicException($till->getNumber());
            $entries[(int) $entry->getId()] = $entry;
        }
        foreach ($entries as $entry) {
            foreach ($entry->getLines() as $line) {
                $key = match (substr($line->getAccount()->getNumber(), 0, 4)) {
                    '4457' => 'vat', '4671' => 'others', default => str_starts_with($line->getAccount()->getNumber(), '70') ? 'sales' : null,
                };
                if (null !== $key) {
                    $weeks[$key] += $line->getCredit()->cents - $line->getDebit()->cents;
                }
            }
        }
        self::assertSame(['sales' => 23_753_500, 'vat' => 2_696_280, 'others' => 151_500], $days);
        self::assertSame($days, $weeks);

        $pieces = [];
        foreach ($entityManager->getRepository(Document::class)->findBy(['dossier' => $this->dossier]) as $piece) {
            if (null !== $piece->getEinvoiceXml()) {
                $pieces[(string) ($piece->getNumber() ?? '')] = $piece->getEntry()?->getDocument();
            }
        }
        self::assertCount(4, $pieces);
        self::assertEqualsCanonicalizing(['ATP-2611-05461', 'CHL-26-185', 'HSL-26-0251'], array_values(array_filter($pieces)));
    }

    /** Filed from January to November with no gap to the books, at three rates, the platform's commission reverse charged. */
    private function checkTheVatReturns(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $states = $due = $platform = [];
        foreach ($returns->periods($this->dossier) as $row) {
            $states[] = $row['state'];
            $bench = $returns->workbench($this->dossier, $row['period']);
            $turnover = $bench->checks($bench->computation->values)[0];
            self::assertTrue($turnover->isOk(), $row['period']->label().' : une déclaration juste se cadre.');
            self::assertSame([], $bench->doubts(), $row['period']->label().' : rien à vérifier dans une année juste.');
            $platform[] = ($bench->computation->values['A3'] ?? null)?->toArray()['base'] ?? 0;
            if (VatReturnState::Filed !== $row['state']) {
                continue;
            }
            $due[] = $row['due'];
            foreach ($bench->checks($bench->declared()) as $check) {
                self::assertSame([0, 0], [$check->typed, $check->unread], $row['period']->label().' : '.$check->label);
            }
        }
        self::assertSame([...array_fill(0, 11, VatReturnState::Filed), VatReturnState::ToPrepare], $states);
        // January, April, May and June end on a credit, the last three because of the renovation.
        self::assertSame([0, 153, 2_709, 0, 0, 0, 1_438, 8_668, 6_457, 4_179, 2_193], $due);
        self::assertSame([928, 122, 759, 906, 904, 955, 1_828, 2_601, 2_878, 1_942, 1_266, 661], $platform);
        $late = array_filter(self::getContainer()->get(VatFilingRepository::class)->findBy(['dossier' => $this->dossier]), static fn (VatFiling $filing): bool => $filing->isLate() || $filing->getPaidOn() > $filing->getDueOn());
        self::assertSame([], array_map(static fn (VatFiling $filing): string => $filing->getNumber(), $late));
    }

    /** Thirteen months closed, every payslip validated, no control in fault, the branch's minimum read on each. */
    private function checkThePayroll(): void
    {
        $container = self::getContainer();
        self::assertCount(13, $container->get(PayrollMonthClosureRepository::class)->findBy([]));
        $book = $container->get(PayslipBook::class);
        $plan = $book->plan($this->dossier);
        $count = 0;
        $gross = $net = $taken = $minimums = [];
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
                        if ('H08' === $number && $month >= '2026-10') {
                            $minimums[$month][] = $item['text'];
                        }
                    }
                }
                self::assertGreaterThan(0, $minimum, $at);
            }
            $taken[$number] = $days;
        }
        ksort($gross);
        ksort($net);
        self::assertSame(162, $count);
        // The amounts prepared, but January, September, November (an absence is taken off at the month's real hours, not at 169 h) and
        // December (the dismissal allowance is out of the gross; the ceilings of H14's last month are those of his year).
        self::assertSame([
            '2025-12' => 2_686_676, '2026-01' => 2_657_261, '2026-02' => 2_648_051, '2026-03' => 2_664_311, '2026-04' => 2_654_536, '2026-05' => 2_611_591, '2026-06' => 2_934_422,
            '2026-07' => 3_247_057, '2026-08' => 3_277_798, '2026-09' => 2_879_192, '2026-10' => 2_701_503, '2026-11' => 2_649_727, '2026-12' => 2_991_215,
        ], $gross);
        self::assertSame([
            '2025-12' => 1_883_533, '2026-01' => 2_033_444, '2026-02' => 1_864_962, '2026-03' => 1_871_506, '2026-04' => 1_863_786, '2026-05' => 1_868_549, '2026-06' => 2_052_500,
            '2026-07' => 2_281_606, '2026-08' => 2_321_999, '2026-09' => 2_015_065, '2026-10' => 1_889_300, '2026-11' => 1_918_559, '2026-12' => 2_419_478,
        ], $net);
        // Two weeks in January, one in November and the rest: thirty working days; the apprentice at school during the closures.
        $all = array_fill_keys(['H01', 'H02', 'H03', 'H04', 'H05', 'H06', 'H07', 'H08', 'H09', 'H10', 'H11', 'H12', 'H13', 'H14'], 30.0);
        self::assertSame(['H05' => 6.0, 'H12' => 0.0, 'H13' => 0.0] + $all, ['H05' => $taken['H05'], 'H12' => $taken['H12'], 'H13' => $taken['H13']] + $taken);
        // Mission M6 (step 9D.C): kept at 12,70 on 01/11, H08 would be 0,10 an hour short of the new grid; this template raises him.
        self::assertSame(['2026-10', '2026-11', '2026-12'], array_keys($minimums));
        self::assertStringContainsString('12,7 €', $minimums['2026-10'][0]);
        self::assertStringContainsString('niveau II-2 (12,55', $minimums['2026-10'][1]);
        self::assertStringContainsString('12,8 €', $minimums['2026-11'][0]);
        self::assertStringContainsString('niveau II-2 (12,80', $minimums['2026-11'][1]);
    }

    /**
     * Payslips the case's own script gives to the cent, which reads neither the engine nor its results: gross, employee and employer
     * contributions, net social, net taxable, tax, net paid, employer's cost. H12's August: 39 hours, meals, a public holiday; H05: the
     * apprentice under 18, then his second year; H06, the month after his sick leave; H14's December: a prorated month, forty-one days of leave,
     * the ceilings of the year (45 992,90, above his 30 344,16), 2 950,68 of allowance free of contributions. H13, two months to the day with
     * no rate sent (step 14.1): 1 678,64 - 766 and 2 006,55 - 766 are both under the first bracket of the neutral grid, no tax.
     */
    private function checkTheRecalculatedPayslips(): void
    {
        $expected = [
            ['H01', '2025-12-01', ['3153.74', '644.70', '1025.21', '2509.04', '2190.56', '107.34', '2216.02', '4178.95']],
            ['H01', '2026-07-01', ['3537.05', '699.53', '1128.81', '2837.52', '2309.21', '113.15', '2524.27', '4665.86']],
            ['H04', '2026-07-01', ['1545.34', '341.44', '222.92', '1203.90', '1163.95', '0.00', '1108.20', '1768.26']],
            ['H05', '2026-07-01', ['883.72', '4.17', '33.76', '879.55', '0.00', '0.00', '679.45', '917.48']],
            ['H05', '2026-09-01', ['988.06', '16.03', '37.75', '972.03', '0.00', '0.00', '824.13', '1025.81']],
            ['H06', '2026-10-01', ['2691.09', '564.77', '663.15', '2126.32', '1947.90', '70.12', '1864.80', '3354.24']],
            ['H08', '2026-12-01', ['2402.83', '506.98', '426.75', '1895.85', '1739.07', '33.04', '1669.65', '2829.58']],
            ['H12', '2026-08-01', ['2404.64', '497.57', '359.20', '1907.07', '1669.87', '8.35', '1716.02', '2763.84']],
            ['H12', '2026-09-01', ['3259.26', '690.59', '1156.50', '2568.67', '2445.29', '129.60', '2247.67', '4415.76']],
            ['H13', '2026-07-01', ['2058.42', '438.69', '297.04', '1619.73', '1678.64', '0.00', '1428.33', '2355.46']],
            ['H14', '2026-12-01', ['4847.54', '1044.63', '3343.80', '3802.91', '3852.67', '34.67', '6622.34', '8191.34']],
        ];
        // Step 9D.R1: recalculated by `tests/Service/Payroll/Engine/reference/revue_conventions.py`, section IDCC 1979 (its 162 payslips agree, the net taxable to a cent).
        // The January closure, the supervisor (H01), the part-timer (H11), the apprentice under half the SMIC, H06's sixteen days kept,
        // the seasonal worker's leave, the grid of 01/11, the SMIC of 01/12.
        $expected = [
            ...$expected,
            ['H10', '2025-12-01', ['2619.94', '539.86', '550.27', '2080.08', '1819.51', '40.03', '1854.37', '3170.21']],
            ['H01', '2026-01-01', ['3035.99', '636.30', '917.23', '2399.69', '2215.07', '108.54', '2265.65', '3953.22']],
            ['H02', '2026-01-01', ['2640.30', '556.94', '623.01', '2083.36', '1928.16', '61.70', '1996.16', '3263.31']],
            ['H11', '2026-01-01', ['1760.46', '400.41', '275.88', '1360.05', '1434.10', '0.00', '1334.55', '2036.34']],
            ['H05', '2026-03-01', ['782.56', '3.70', '29.91', '778.86', '0.00', '0.00', '642.86', '812.47']],
            ['H12', '2026-07-01', ['2382.28', '496.31', '362.46', '1885.97', '1676.98', '8.38', '1686.19', '2744.74']],
            ['H14', '2026-07-01', ['2447.43', '502.81', '374.04', '1944.62', '1676.97', '15.09', '1738.13', '2821.47']],
            ['H06', '2026-09-01', ['1137.86', '253.67', '266.43', '884.19', '824.94', '29.70', '810.99', '1404.29']],
            ['H13', '2026-08-01', ['2460.53', '524.39', '645.19', '1936.14', '2006.55', '0.00', '1753.44', '3105.72']],
            ['H08', '2026-11-01', ['2348.97', '496.39', '378.28', '1852.58', '1701.57', '32.33', '1689.75', '2727.25']],
            ['H11', '2026-11-01', ['1755.02', '399.26', '270.50', '1355.76', '1429.65', '0.00', '1225.26', '2025.52']],
            ['H11', '2026-12-01', ['1819.46', '412.98', '331.15', '1406.48', '1482.21', '0.00', '1213.32', '2150.61']],
            ['H03', '2026-12-01', ['2353.26', '497.03', '383.03', '1856.23', '1703.17', '13.63', '1649.44', '2736.29']],
        ];
        foreach ($expected as [$number, $month, $figures]) {
            $payslip = $this->frozen($number, $month);
            $totals = $payslip->totals;
            self::assertSame($figures, array_map(
                static fn (Money $amount): string => (string) $amount->toDecimal(),
                [$payslip->gross, $totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay, $totals->employerCost],
            ), $number.' '.$month);
        }
        self::assertSame(['295068', '371162'], array_map(fn (string $row): string => (string) $this->frozen('H14', '2026-12-01')->row($row)?->employeeAmount->cents, ['3100', '1320']));
    }

    /** The budget of 2026 (budgets.yaml), as the screens compute it. */
    private function checkTheBudget(): void
    {
        $budgets = self::getContainer()->get(BudgetRepository::class)->findBy([]);
        self::assertCount(1, $budgets);
        ['cash' => $cash, 'statements' => $statements] = self::getContainer()->get(BudgetReader::class)->calculate($budgets[0]);
        self::assertNotNull($cash);
        self::assertNotNull($statements);
        // No article of the budget is stocked: the opening stock is not eaten in January.
        self::assertSame(0, Money::sum($statements->lines['stocks'])->cents);
        // The renovation counted once: 5 × 1 730,00 + 7 × (1 765,00 + 790,00), the year's 26 530,52 to the rounding of the scenario.
        self::assertSame(2_653_500, Money::sum($cash->depreciation)->cents);
        // The external charges are paid in their month: the opening debt to the suppliers is renewed, not paid on top.
        self::assertSame(2_157_580, $statements->liabilities['payables']->cents);
        self::assertSame(-4_137_627, $statements->net->cents);
        self::assertSame(2_985_971, $cash->closingCash()->cents);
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
        // The case aims at 80 816,63 and 6 808,19: LISEZ-MOI, « Installé dans Peyra ».
        self::assertSame([
            '512100' => [167_350, '2026-05-15', 7_365_826],
            '512200' => [34_934, '2026-07-15', 680_819],
            '530000' => [40_000, '2026-01-05', 151_576],
        ], $lowest);
    }

    /**
     * The inventory of inventory.yaml and year.yaml replayed on the template, which stays before it. The case prepared 19 610,98
     * before tax, 2 941,65 of tax and 16 669,33: the payroll costs 1 491,25 less (checkThePayroll()) and the interest accrued on the two
     * loans, which it left out, 123,92 (3,45 and 120,47): 20 978,31. Tax at the SMEs' 15 %: 20 978 x 15 % = 3 146,70, 3 147. The stocks,
     * counted each month, vary from their last count (6 900,00 and 24 600,00).
     */
    private function closeTheYear(): void
    {
        $container = self::getContainer();
        $teacher = new User('uid:auberge', 'prof.auberge', 'Prof Auberge', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], new \DateTimeImmutable('2026-12-24 08:00'));
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($teacher);
        $entityManager->flush();
        $container->get(DossierContext::class)->within($this->dossier, function () use ($teacher): void {
            $container = self::getContainer();
            $container->get(AnswerGestures::class)->play($this->dossier, ['dotations', 'inventory', 'corporate_tax', 'validate'], $teacher, new \DateTimeImmutable('2026-12-24 10:10'), 'inventaire du cas');

            $expected = [
                '310000' => 826_000, '370000' => 2_618_000, '397000' => -48_600, '486000' => 180_000, '487000' => -458_000, '408100' => -407_959, '428200' => -3_623_584,
                '438200' => -742_835, '168800' => -12_392, '444000' => 33_300, '164100' => -310_288, '164200' => -7_413_425, '681110' => 500, '681120' => 2_652_552, '695000' => 314_700,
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
            self::assertSame(1_783_131, $report->netResult()->amount->cents);
            self::assertSame([20_978, 20_978, 3_147], [$tax->result->value('XN'), $tax->tax->reducedBase, $tax->tax->tax]);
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
