<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\EInvoicing\Platform\IssuedEInvoices;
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
use App\Tests\Support\ChecksTheBudget;
use App\Tests\Support\FilesDecemberVat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The second template of the case `fixtures/cases/trois-rivieres/` (step 9B.6): April to December 2026 in the books at
 * 31/12, before the inventory; then (step 9B.7) its inventory, depreciation and corporate tax passed through the
 * screens' doors, and the result of 2026. The bank balances and the payroll amounts are the engine's; their gaps to the
 * prepared figures are explained in the case's LISEZ-MOI.
 */
final class TroisRivieresYearTest extends KernelTestCase
{
    use ChecksTheBudget;
    use FilesDecemberVat;

    /**
     * The turnover due, month by month, worked out from the ledger (step 11.2b), in cents: accounts 70; less billed with
     * its VAT waiting; less the deferred revenue taken back (January); plus collected; plus the advance (March) or the asset
     * sold (July). December: 101 975,00 - 101 975,00 + 91 975,00.
     */
    private const array BRIDGES = [
        [8_957_500, -7_697_500, -1_260_000, 8_017_500],
        [8_017_500, -8_017_500, 7_422_500],
        [8_877_500, -8_877_500, 8_017_500, 50_000],
        [9_297_500, -9_297_500, 8_877_500],
        [11_217_500, -11_217_500, 9_247_500],
        [11_667_500, -11_667_500, 11_217_500],
        [7_657_500, -7_657_500, 11_667_500, 25_000],
        [7_217_500, -7_217_500, 7_657_500],
        [7_777_500, -7_777_500, 7_217_500],
        [7_957_500, -7_957_500, 7_777_500],
        [7_897_500, -7_897_500, 7_957_500],
        [10_197_500, -10_197_500, 9_197_500],
    ];

    private Dossier $dossier;

    public function testTheWholeYearHoldsTogether(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-22 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'trois-rivieres']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Expertise Trois Rivières, exercice 2026' === $template->getLibraryTitle()) {
                $this->dossier = $template;
            }
        }
        self::assertSame('2026-12-31', $this->dossier->getDossierDate()->format('Y-m-d'));
        self::assertSame(TemplateLevel::Second, $this->dossier->getLibraryLevel());

        $container->get(DossierContext::class)->within($this->dossier, function (): void {
            $container = self::getContainer();
            self::assertSame([], $container->get(EntryRepository::class)->findDrafts(), 'Tout est validé au 31/12.');
            $reading = $container->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated);
            self::assertTrue($reading->report()->isBalanced(), 'Le bilan s’équilibre.');
            // The budget. By hand: 1 044 002,40 of sales less 963 207,90 of charges, 25 % of tax; the depreciation is the register's.
            $this->assertTheBudget(['sales' => 104_400_240, 'net' => 6_059_587, 'payables' => 794_308, 'liabilities' => 9_249_271, 'depreciation' => 2_983_000, 'closingCash' => 15_605_676, 'lowestCash' => 5_101_199]);
            self::assertSame(0, $this->varianceSalesLessTheBooks($this->dossier));

            // Every return of January to November filed, with no gap to the books, the turnover brought from the
            // accounts 70 to what was collected (step 11.2b).
            $returns = $container->get(VatReturns::class);
            $states = [];
            $due = [];
            $bridges = self::BRIDGES;
            foreach ($returns->periods($this->dossier) as $row) {
                $states[] = $row['state'];
                $bench = $returns->workbench($this->dossier, $row['period']);
                $turnover = $bench->checks($bench->computation->values)[0];
                self::assertTrue($turnover->isOk(), $row['period']->label().' : une déclaration juste se cadre.');
                self::assertSame([], $bench->doubts(), $row['period']->label().' : rien à vérifier dans une année juste.');
                self::assertSame(array_shift($bridges), array_column($turnover->steps, 'amount'), $row['period']->label());
                if (VatReturnState::Filed !== $row['state']) {
                    continue;
                }
                $due[] = $row['due'];
                foreach ($bench->checks($bench->declared()) as $check) {
                    self::assertSame([0, 0], [$check->typed, $check->unread], $row['period']->label().' : '.$check->label);
                }
            }
            self::assertSame([...array_fill(0, 11, VatReturnState::Filed), VatReturnState::ToPrepare], $states);
            self::assertSame([13_216, 11_933, 13_189, 14_739, 15_855, 19_977, 13_187, 13_045, 12_041, 12_527, 13_581], $due);

            // Thirteen pay months closed (December 2025 to December 2026), every payslip validated, no control in fault,
            // the minimum among those passed.
            self::assertCount(13, $container->get(PayrollMonthClosureRepository::class)->findBy([]));
            $book = $container->get(PayslipBook::class);
            $plan = $book->plan($this->dossier);
            $count = 0;
            foreach ($container->get(EmployeeRepository::class)->findBy(['dossier' => $this->dossier]) as $employee) {
                foreach ($container->get(MonthlyPayslipRepository::class)->findOfEmployee($employee) as $payslip) {
                    ++$count;
                    $at = $employee->getRegistrationNumber().' '.$payslip->getMonth()->format('Y-m');
                    self::assertTrue($payslip->isValidated(), $at);
                    $result = $book->resultOf($payslip)['payslip'];
                    $elements = PayslipElements::fromArray($payslip->getElements());
                    $check = $book->entryCheck($employee, $payslip->getMonth(), $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result, $plan, null);
                    $minimum = 0;
                    foreach ($book->controls($employee, $payslip->getMonth(), $elements, $result, $check)->items as $item) {
                        self::assertNotSame(PayslipControls::FAULT, $item['tone'], $at.' : '.$item['text']);
                        $minimum += (int) (str_contains($item['text'], 'minimum') || str_contains($item['text'], 'SMIC'));
                    }
                    self::assertGreaterThan(0, $minimum, $at);
                }
            }
            self::assertSame(137, $count);

            // An absence at the hourly rate of the month's real hours, on every payslip (step 9B.6b). T07's April: 21 days
            // of 7 h, Easter Monday out: 2 650,00 / 147 = 18,0272; 14 days, 98 h. The complement keeps her net.
            $april = $this->frozen('T07', '2026-04-01');
            self::assertSame(['98.00', '18.0272', '-1766.67'], [(string) $april->row('1210')?->base?->toScale(2), (string) $april->row('1210')?->employeeRate, $this->line($april, '1210')]);
            self::assertSame(['1688.00', '1221.16'], $this->grossAndNet('T07', '2026-04-01'));

            // August kept at the salary, T04: 2 950,00 / 147 = 20,0680 × 140 h = 2 809,52, above the tenth (12 × 2 950,00 / 10
            // × 23/30 = 2 714,00).
            $august = $this->frozen('T04', '2026-08-01');
            self::assertSame(['-2809.52', '2809.52', null], [$this->line($august, '1300'), $this->line($august, '1310'), $this->line($august, '1350')]);
            // August at the tenth, T08: 2 100,00 / 147 = 14,2857 × 140 h = 2 000,00 kept; June 2025 to May 2026
            // 27 131,40 / 10 × 23/30 = 2 080,07.
            $august = $this->frozen('T08', '2026-08-01');
            self::assertSame(['-2000.00', '2080.07'], [$this->line($august, '1300'), (string) $this->money($august, '1310')->plus($this->money($august, '1350'))->toDecimal()]);

            // The days of leave taken, employee by employee: 30 (22,5 rounded up to 23 for T11) acquired at 31/05/2026, all
            // taken by December, none in the tax season; T10 and T12 take none.
            self::assertSame(
                ['T01' => '23+7', 'T02' => '23+7', 'T03' => '24+6', 'T04' => '23+7', 'T05' => '24+6', 'T06' => '24+6', 'T07' => '23+7', 'T08' => '7+23', 'T09' => '24+6', 'T10' => '', 'T11' => '17+6', 'T12' => ''],
                $this->leaveTaken(),
            );

            // T08 leaves in September (her 10 days at the tenth of 9 198,13, her leave of the summer in it: 919,81); T10's
            // contract ends in June.
            self::assertSame('919.81', $this->line($this->frozen('T08', '2026-09-01'), '1320'));
            self::assertSame(['8845.32', '6590.99'], $this->grossAndNet('T08', '2026-09-01'));
            self::assertSame(['4133.09', '2877.81'], $this->grossAndNet('T10', '2026-06-01'));

            $this->checkTheIndependentPayslips();

            // The banks at 31/12: the case targets 133 147,07 and 9 369,61 (the gaps are in its LISEZ-MOI).
            self::assertSame(13_013_783, $this->balance('512100'));
            self::assertSame(923_661, $this->balance('512200'));
            $statements = $container->get(BankStatementRepository::class)->findBy([]);
            self::assertCount(24, $statements);
            self::assertSame([], array_filter($statements, static fn ($statement): bool => !$statement->isReconciled()));
            $this->checkTheElectronicInvoicing();
        });

        $this->closeTheYear();
    }

    /**
     * Sixteen payslips recalculated by a script written for the check (steps 9B.10 and 9B.10b), which reads neither the engine nor
     * the prepared data: `tests/Service/Payroll/Engine/reference/revue_conventions.py`, section IDCC 787. Gross, employee
     * and employer contributions, net social, net taxable, tax, net paid, employer's cost: to the cent.
     */
    private function checkTheIndependentPayslips(): void
    {
        $expected = [
            ['T01', '2025-12-01', ['4395.87', '986.38', '1941.60', '3409.49', '3569.11', '374.76', '3034.73', '6337.47']],
            ['T01', '2026-03-01', ['4398.66', '988.01', '1897.53', '3410.65', '3570.39', '374.89', '3035.76', '6296.19']],
            ['T02', '2026-03-01', ['4014.43', '903.86', '1694.23', '3110.57', '3259.30', '267.26', '2843.31', '5708.66']],
            ['T02', '2026-08-01', ['4015.78', '948.93', '1763.64', '3066.85', '3215.61', '263.68', '2803.17', '5779.42']],
            ['T03', '2026-07-01', ['3574.56', '808.54', '1450.62', '2766.02', '2901.94', '185.72', '2580.30', '5025.18']],
            ['T04', '2026-08-01', ['2950.00', '673.22', '1058.34', '2276.78', '2394.53', '110.15', '2166.63', '4008.34']],
            ['T05', '2026-12-01', ['2136.42', '493.30', '662.54', '1643.12', '1736.26', '36.46', '1606.66', '2798.96']],
            ['T06', '2026-04-01', ['2464.00', '533.87', '501.40', '1930.13', '1787.88', '53.64', '1876.49', '2965.40']],
            ['T07', '2026-04-01', ['1688.00', '396.90', '590.14', '1291.10', '1371.39', '69.94', '1221.16', '2278.14']],
            ['T07', '2026-08-01', ['2829.05', '642.21', '928.13', '2186.84', '2299.84', '117.29', '2069.55', '3757.18']],
            ['T08', '2026-08-01', ['2344.50', '538.03', '573.70', '1806.47', '1905.57', '81.94', '1724.53', '2918.20']],
            ['T08', '2026-09-01', ['8845.32', '1945.23', '5262.63', '6900.09', '7188.43', '309.10', '6590.99', '14107.95']],
            ['T09', '2026-07-01', ['1462.41', '348.41', '285.32', '1114.00', '1187.82', '0.00', '1114.00', '1747.73']],
            ['T10', '2026-06-01', ['4133.09', '922.55', '2281.31', '3210.54', '3360.92', '332.73', '2877.81', '6414.40']],
            ['T11', '2026-09-01', ['952.18', '10.16', '36.21', '942.02', '0.00', '0.00', '942.02', '988.39']],
            ['T12', '2026-09-01', ['2950.00', '673.22', '1058.33', '2276.78', '2394.53', '126.91', '2149.87', '4008.33']],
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

    /**
     * September to December on the simulated platform (step 9B.7b, `einvoicing.yaml`), written by hand from the file and
     * the entries: FV-2026-0238 to 0345 less the four groups of small files (C0900) are 104 invoices, six of them to
     * the two associations outside VAT; the 98 others are deposited but for FV-2026-0342 and 0343.
     */
    private function checkTheElectronicInvoicing(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $platform = $container->get(EInvoicePlatform::class);

        $invoices = array_values(array_filter(
            $entityManager->getRepository(SalesDocument::class)->findBy(['dossier' => $this->dossier, 'type' => SalesDocumentType::Invoice]),
            static fn (SalesDocument $document): bool => $document->getDate()->format('Y-m-d') >= '2026-09-01',
        ));
        self::assertCount(104, $invoices);
        $statuses = [];
        $toDeposit = [];
        foreach ($invoices as $invoice) {
            $number = (string) $invoice->getNumber();
            // The entry's own amounts, its VAT due on receipt.
            $owed = $vat = Money::zero();
            foreach ($invoice->getEntry()?->getLines() ?? [] as $line) {
                $owed = str_starts_with($line->getAccount()->getNumber(), '411') ? $owed->plus($line->getDebit()) : $owed;
                $vat = '445800' === $line->getAccount()->getNumber() ? $vat->plus($line->getCredit()) : $vat;
            }
            $totals = $invoice->getTotals();
            self::assertTrue($vat->isPositive(), $number);
            self::assertSame([$owed->cents, $vat->cents], [$totals->includingTax->cents, Money::sum(array_map(static fn ($line): Money => $line->vat, $totals->vatLines))->cents], $number);
            self::assertTrue($invoice->isVatOnReceipts(), $number);
            self::assertFalse($invoice->getDebitsOption() ?? false, $number);
            self::assertSame('services', $invoice->getOperationCategory()?->value, $number);
            $einvoice = $platform->ofSalesDocument($invoice);
            if (null === $einvoice) {
                $toDeposit[$number] = $invoice->getCustomer()->isIndividual();
                continue;
            }
            $latest = $platform->latestOf($einvoice)?->getCode()->value;
            $statuses[$latest] = ($statuses[$latest] ?? 0) + 1;
        }
        ksort($toDeposit);
        self::assertSame(['FV-2026-0259' => true, 'FV-2026-0286' => true, 'FV-2026-0312' => true, 'FV-2026-0338' => true, 'FV-2026-0342' => false, 'FV-2026-0343' => false, 'FV-2026-0344' => true, 'FV-2026-0345' => true], $toDeposit);
        // Collected: the 51 direct debits of September to November, the 17 of December, 15 transfers up to 26/11. Left at
        // 205: the seven paid from 21/12; at 204: 0333, 0334, 0335 and 0337.
        ksort($statuses);
        self::assertSame([204 => 4, 205 => 7, 207 => 1, 210 => 1, 212 => 83], $statuses);
        $disputed = $platform->issued($this->dossier, 'FV-2026-0336') ?? throw new \LogicException('0336');
        self::assertSame(LifecycleStatus::Disputed, $platform->latestOf($disputed)?->getCode());
        $refused = $platform->issued($this->dossier, 'FV-2026-0341') ?? throw new \LogicException('0341');
        self::assertSame('MONTANT_ERR', $platform->latestOf($refused)?->getReasonCode());
        self::assertTrue($platform->awaitsCancellation($refused), 'Son avoir interne reste à établir.');

        // What is left to declare « Encaissée »: the seven receipts of 21 to 28/12 from professionals.
        $left = [];
        foreach ($container->get(IssuedEInvoices::class)->rows($this->dossier) as $row) {
            if (null !== $row->toDeclare) {
                $left[$row->einvoice->getNumber()] = $row->toDeclare->cents;
            }
        }
        ksort($left);
        self::assertSame(['FV-2026-0307' => 296_400, 'FV-2026-0308' => 230_400, 'FV-2026-0309' => 92_400, 'FV-2026-0310' => 114_000, 'FV-2026-0311' => 37_800, 'FV-2026-0315' => 192_000, 'FV-2026-0316' => 264_000], $left);

        // The association's subscription, transactions of its three decades then its payments of October and November;
        // the decade of 01/10 six days late. December's two decades wait, and its payments.
        $filed = array_map(
            static fn (EReportingFiling $filing): array => [$filing->getKind()->value, $filing->getPeriodStart()->format('m-d'), $filing->isDeposited(), $filing->getFiledOn() > $filing->getDueOn()],
            $entityManager->getRepository(EReportingFiling::class)->findBy(['dossier' => $this->dossier], ['kind' => 'ASC', 'periodStart' => 'ASC']),
        );
        self::assertSame([['payments', '10-01', true, false], ['payments', '11-01', true, false], ['transactions', '09-01', true, false], ['transactions', '10-01', true, true], ['transactions', '11-01', true, false]], $filed);
        $filings = $container->get(EReportingFilings::class);
        $waiting = [];
        foreach (EReportingKind::cases() as $kind) {
            foreach ($filings->calendar($this->dossier, $kind) as $row) {
                if (null === $row['deposited'] && !$filings->content($this->dossier, $row['period'], [], $kind)->isEmpty()) {
                    $waiting[] = $kind->value.' '.$row['period']->start->format('m-d');
                }
            }
        }
        self::assertSame(['transactions 12-11', 'transactions 12-01', 'payments 12-01'], $waiting);

        // Three invoices of November received in Factur-X, posted; one of December, for another company, posted nowhere.
        $pieces = [];
        foreach ($entityManager->getRepository(Document::class)->findBy(['dossier' => $this->dossier], ['documentDate' => 'ASC', 'id' => 'ASC']) as $piece) {
            if (null !== $piece->getEinvoiceXml()) {
                $pieces[(string) ($piece->getNumber() ?? '')] = $piece->getEntry()?->getDocument();
            }
        }
        self::assertCount(4, $pieces);
        self::assertSame(['CP-2611-0019' => 'CP-2611-0019', 'RIS-2026-0274' => 'RIS-2026-0274', 'BPR-26-0903' => 'BPR-26-0903'], array_filter($pieces));
    }

    /**
     * The year-end of 2026 (step 9B.7). Expected by hand from the case's files, never read from the engine.
     *
     * Paid leave: the period ended on 31/05 is all taken, so 17,5 days acquired since 01/06 (10 for T12, hired on 01/09)
     * at December's salary and seniority bonus ÷ 26, rounded employee by employee: 4 398,66, 4 014,43, 3 345,77,
     * 2 982,89, 2 089,23, 2 200,00, 2 814,43, 1 365,10, 952,18 and, for T12, 2 950,00 = 17 397,97; charges 45,8 % = 7 968,27.
     *
     * Result before tax: the prepared 91 991,45, plus T07's April kept at the net by the engine (salaries -130,45, their
     * charges -105,44 and taxes -3,25), less the card fee of March (9,50), plus 2,87 of accrued interest the engine counts
     * on 20 days and not 21: 92 223,96; less (step 9B.10b) the 130,58 of CPF contribution on T10's fixed-term contract and
     * the employer's 58,86 of T02's CET caught up in August: 92 034,52. Tax on 92 035: 15 % x 42 500 + 25 % x 49 535 =
     * 18 758,75, 18 759 (prepared: 18 747,86).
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

            self::assertSame(-1_739_797, $this->balance('428200'));
            self::assertSame(-796_827, $this->balance('438200'));
            // Fees of 2027 billed in advance, the maintenance of the GED paid for a year, the work in progress.
            self::assertSame(-1_300_000, $this->balance('487000'));
            self::assertSame(279_000, $this->balance('486000'));
            self::assertSame(3_423_600, $this->balance('345000'));
            // Lapalisse Fret was written off in September: nothing doubtful is left.
            self::assertSame([0, 0, 0], [$this->balance('416000'), $this->balance('491000'), $this->balance('681740')]);
            self::assertSame(2_983_000, $this->balance('681110') + $this->balance('681120'));

            $reading = $container->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated);
            self::assertTrue($reading->report()->isBalanced(), 'Le bilan s’équilibre après inventaire.');
            self::assertSame(7_327_552, $reading->report()->netResult()->amount->cents);

            $corporate = $container->get(CorporateTaxReturns::class);
            // A new request reads the books again: the tax's workbench is memoised within one.
            $corporate->reset();
            $exercise = $corporate->exercise($this->dossier) ?? throw new \LogicException('2026');
            $tax = $corporate->workbench($this->dossier, $exercise, false) ?? throw new \LogicException('2026');
            self::assertSame([92_035, 18_759], [$tax->result->value('XN'), $tax->tax->tax]);
            self::assertSame([], $tax->gaps(), 'La 2058-A reprend les livres, l’impôt passé.');
            $liasse = $container->get(Liasses::class)->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The liasse of 2026.');
            foreach ($liasse->checks as $check) {
                self::assertTrue($check->holds(), $check->rule->label.' : '.$check->gap());
            }

            // 13 000,00 of December's fees deferred to 2027 change nothing to the VAT of the month.
            $turnover = $this->fileDecemberUnderBlockingControls($this->dossier);
            self::assertSame([9_197_500, [8_897_500, -10_197_500, 1_300_000, 9_197_500]], [$turnover->accounting, array_column($turnover->steps, 'amount')]);
        });
    }

    /** @return array{string, string} */
    private function grossAndNet(string $number, string $month): array
    {
        $frozen = $this->frozen($number, $month);

        return [(string) $frozen->gross->toDecimal(), (string) $frozen->totals->netPay->toDecimal()];
    }

    private function frozen(string $number, string $month): Payslip
    {
        $employee = self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($this->dossier, $number) ?? throw new \LogicException($number);
        $payslip = self::getContainer()->get(PayslipBook::class)->payslipOf($employee, new \DateTimeImmutable($month)) ?? throw new \LogicException($number.' '.$month);

        return PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
    }

    private function money(Payslip $payslip, string $code): Money
    {
        return $payslip->row($code)->employeeAmount ?? Money::zero();
    }

    private function line(Payslip $payslip, string $code): ?string
    {
        $row = $payslip->row($code);

        return null === $row ? null : (string) $row->employeeAmount->toDecimal();
    }

    /** @return array<string, string> the working days of leave each payslip pays, « 23+7 », by registration number */
    private function leaveTaken(): array
    {
        $taken = [];
        foreach (self::getContainer()->get(EmployeeRepository::class)->findBy(['dossier' => $this->dossier], ['registrationNumber' => 'ASC']) as $employee) {
            $days = [];
            foreach (self::getContainer()->get(MonthlyPayslipRepository::class)->findOfEmployee($employee) as $payslip) {
                $elements = PayslipElements::fromArray($payslip->getElements());
                self::assertSame(AbsenceMethod::RealHours, $elements->absenceMethod);
                if (null !== $elements->paidLeave) {
                    self::assertGreaterThanOrEqual('2026-07', $payslip->getMonth()->format('Y-m'));
                    $days[$payslip->getMonth()->format('Y-m')] = (string) $elements->paidLeave->daysTaken->toBigDecimal()->strippedOfTrailingZeros();
                }
            }
            ksort($days);
            $taken[$employee->getRegistrationNumber()] = implode('+', $days);
        }

        return $taken;
    }

    /** An account's balance in cents (debit positive) at 31/12/2026, validated entries. */
    private function balance(string $number): int
    {
        $account = self::getContainer()->get(AccountRepository::class)->findOneByNumber($this->dossier, $number) ?? throw new \LogicException($number);
        $totals = self::getContainer()->get(LedgerReader::class)->accountTotals($this->dossier, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), EntryScope::Validated);

        return ($totals[(int) $account->getId()] ?? null)?->balance()->cents ?? 0;
    }
}
