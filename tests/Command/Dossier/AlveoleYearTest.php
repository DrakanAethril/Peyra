<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Entity\Sales\SalesSequence;
use App\Entity\Tax\VatFiling;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\EInvoicing\EReportingKind;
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
use App\Repository\Tax\VatFilingRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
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
 * The second template of the case `fixtures/cases/alveole/` (steps 9C.6 to 9C.7b): April to December 2026 in the books at 31/12,
 * before the inventory, which the test replays. The VAT is the case's own; the payslips below were recalculated by hand from the texts, and the bank
 * balances' gaps to the prepared figures are explained in the case's LISEZ-MOI.
 */
final class AlveoleYearTest extends KernelTestCase
{
    use ChecksTheBudget;
    use FilesDecemberVat;

    /**
     * The turnover due, month by month, worked out from the ledger (step 11.2b), in cents: accounts 70; less billed with
     * its VAT waiting; less the deferred revenue taken back (January); plus collected; plus the advance (January) or the asset
     * sold (September). December: 105 250,00 - 98 750,00 + 105 237,50 = 111 737,50, 6 500,00 of it on line E2.
     */
    private const array BRIDGES = [
        [13_350_000, -10_650_000, -1_200_000, 10_275_000, 700_000],
        [11_750_000, -11_750_000, 11_293_750],
        [14_465_000, -14_465_000, 10_862_500],
        [15_575_000, -14_725_000, 14_277_500],
        [14_925_000, -14_275_000, 13_937_500],
        [15_325_000, -15_325_000, 14_087_500],
        [14_875_000, -14_025_000, 14_437_500],
        [13_425_000, -13_425_000, 13_837_500],
        [13_350_000, -12_700_000, 14_787_500, 60_000],
        [12_950_000, -12_100_000, 12_548_750],
        [10_625_000, -10_625_000, 11_948_750],
        [10_525_000, -9_875_000, 10_523_750],
    ];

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
            $this->checkTheIndependentPayslips();
            $this->checkTheInvoiceOfMarch();
            // The budget. By hand: 1 601 105,00 of sales less 1 503 028,12 of charges, 25 % of tax; the depreciation is the register's
            // 38 020,00 (closeTheYear) to three cents of rounding.
            $this->assertTheBudget(['sales' => 160_110_500, 'net' => 7_355_766, 'payables' => 7_778_400, 'liabilities' => 13_449_876, 'depreciation' => 3_801_997, 'closingCash' => 33_716_578, 'lowestCash' => 17_067_755]);
            self::assertSame(0, $this->varianceSalesLessTheBooks($this->dossier));

            // The case targets 216 348,76 and 19 827,56 for the banks, 70 564,56 for the suppliers.
            self::assertSame(21_307_477, $this->balance('512100'));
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
            $this->checkTheElectronicInvoicing();
        });

        $this->closeTheYear();
    }

    /**
     * Step 9C.7b: the 71 invoices from 01/09 on the simulated platform. By hand: 12 audits of private individuals and 3 invoices abroad
     * stay out; 56 for professionals, 2 left to deposit. Collected: the 44 of September to November less the 6 left to declare.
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
        self::assertCount(71, $invoices);
        $statuses = $outside = $references = [];
        foreach ($invoices as $invoice) {
            $number = (string) $invoice->getNumber();
            $owed = $vat = Money::zero();
            foreach ($invoice->getEntry()?->getLines() ?? [] as $line) {
                $owed = str_starts_with($line->getAccount()->getNumber(), '411') ? $owed->plus($line->getDebit()) : $owed;
                $vat = '445800' === $line->getAccount()->getNumber() ? $vat->plus($line->getCredit()) : $vat;
            }
            $totals = $invoice->getTotals();
            self::assertSame([$owed->cents, $vat->cents], [$totals->includingTax->cents, Money::sum(array_map(static fn ($line): Money => $line->vat, $totals->vatLines))->cents], $number);
            self::assertSame('FR' === $invoice->getCustomer()->getCountry(), $invoice->isVatOnReceipts(), $number);
            self::assertSame('services', $invoice->getOperationCategory()?->value, $number);
            $einvoice = $platform->ofSalesDocument($invoice);
            if (null === $einvoice) {
                $outside[$invoice->getCustomer()->getCode()] = ($outside[$invoice->getCustomer()->getCode()] ?? 0) + 1;
                continue;
            }
            $latest = $platform->latestOf($einvoice)?->getCode()->value;
            $statuses[$latest] = ($statuses[$latest] ?? 0) + 1;
            $references[$invoice->getCustomer()->getCode()] = CiiInvoiceReader::read($einvoice->getXml())->buyerOrderReference;
        }
        ksort($outside);
        self::assertSame(['C0106' => 1, 'C0116' => 1, 'C0124' => 1, 'C0125' => 2, 'C0126' => 12], $outside);
        ksort($statuses);
        self::assertSame([204 => 10, 205 => 3, 207 => 1, 208 => 1, 210 => 1, 212 => 38], $statuses);
        $references = array_filter($references);
        ksort($references);
        self::assertSame(['C0116' => 'Marché 2024-MOE-03', 'C0118' => 'Marché 2025-PI-11', 'C0119' => 'Marché 2024-PI-07'], $references, 'Le marché des acheteurs publics est la référence de l’acheteur (BT-13).');
        $refused = $platform->issued($this->dossier, 'FV-2026-0238') ?? throw new \LogicException('0238');
        self::assertSame('LIVR_INCOMP', $platform->latestOf($refused)?->getReasonCode());
        self::assertTrue($platform->awaitsCancellation($refused), 'Son avoir interne reste à établir.');

        // The public buyers pay 95 %: declared so (9 975,00 of 10 500,00), and nothing is left to declare of the retention.
        $public = $platform->issued($this->dossier, 'FV-2026-0172') ?? throw new \LogicException('0172');
        self::assertSame([997_500, '2026-10-26'], [array_sum($platform->latestOf($public)?->getCollected() ?? []), $platform->latestOf($public)?->getPaidOn()?->format('Y-m-d')]);
        $left = [];
        foreach ($container->get(IssuedEInvoices::class)->rows($this->dossier) as $row) {
            if (null !== $row->toDeclare) {
                $left[$row->einvoice->getNumber()] = $row->toDeclare->cents;
            }
        }
        ksort($left);
        self::assertSame(['FV-2026-0210' => 997_500, 'FV-2026-0211' => 1_596_000, 'FV-2026-0213' => 855_000, 'FV-2026-0218' => 720_000, 'FV-2026-0219' => 300_000, 'FV-2026-0220' => 360_000], $left);

        // The e-reporting: transactions of the six decades with an audit or an invoice abroad, that of 21/09 four days late, and the
        // payments of the audits alone. December waits.
        $filed = array_map(
            static fn (EReportingFiling $filing): array => [$filing->getKind()->value, $filing->getPeriodStart()->format('m-d'), $filing->isDeposited(), $filing->getFiledOn() > $filing->getDueOn()],
            $entityManager->getRepository(EReportingFiling::class)->findBy(['dossier' => $this->dossier], ['kind' => 'ASC', 'periodStart' => 'ASC']),
        );
        self::assertSame([
            ['payments', '09-01', true, false], ['payments', '10-01', true, false], ['payments', '11-01', true, false],
            ['transactions', '09-11', true, false], ['transactions', '09-21', true, true], ['transactions', '10-11', true, false],
            ['transactions', '10-21', true, false], ['transactions', '11-11', true, false], ['transactions', '11-21', true, false],
        ], $filed);
        $filings = $container->get(EReportingFilings::class);
        $waiting = [];
        foreach (EReportingKind::cases() as $kind) {
            foreach ($filings->calendar($this->dossier, $kind) as $row) {
                if (null === $row['deposited'] && !$filings->content($this->dossier, $row['period'], [], $kind)->isEmpty()) {
                    $waiting[] = $kind->value.' '.$row['period']->start->format('m-d');
                }
            }
        }
        sort($waiting);
        self::assertSame(['payments 12-01', 'transactions 12-01', 'transactions 12-11', 'transactions 12-21'], $waiting);

        $pieces = [];
        foreach ($entityManager->getRepository(Document::class)->findBy(['dossier' => $this->dossier], ['documentDate' => 'ASC', 'id' => 'ASC']) as $piece) {
            if (null !== $piece->getEinvoiceXml()) {
                $pieces[(string) ($piece->getNumber() ?? '')] = $piece->getEntry()?->getDocument();
            }
        }
        self::assertCount(4, $pieces);
        self::assertSame(['DAL-2611-0007' => 'DAL-2611-0007', 'VIS-2026-0138' => 'VIS-2026-0138', 'LEA-2026-148' => 'LEA-2026-148'], array_filter($pieces));
    }

    /**
     * Step 9C.7, the inventory of inventory.yaml and year.yaml replayed on the template, which stays before it. Recalculated
     * from the raw entry lines and the texts, without the engine: 183 335,32 before inventory; depreciation -37 390,00
     * (38 020,00 less the camera's 630,00, already posted), work in progress +7 000,00, invoiced in advance -14 000,00,
     * licence +5 400,00, electricity -650,00, dispute +6 000,00, doubtful debtor -2 500,00, leave -25 934,13, its holiday
     * bonus -2 593,41, their charges -13 265,31, accrued interest -99,48 (25 days of 30): 105 302,99. Tax on 105 303 at 25 %
     * alone, the capital closing the SMEs' rate: 26 325,75, 26 326. The case prepared 106 493,15 before tax: the gap is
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
                '491000' => -250_000, '408100' => -78_000, '428200' => -2_852_754, '438200' => -1_326_531, '444000' => -232_600,
            ];
            self::assertSame($expected, array_combine(array_keys($expected), array_map($this->balance(...), array_map(strval(...), array_keys($expected)))));
            self::assertSame(3_802_000, $this->balance('681110') + $this->balance('681120'));

            $report = $container->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated)->report();
            self::assertTrue($report->isBalanced(), 'Le bilan s’équilibre après inventaire.');
            self::assertSame(7_897_699, $report->netResult()->amount->cents);

            $corporate = $container->get(CorporateTaxReturns::class);
            // A new request reads the books again: the tax's workbench is memoised within one.
            $corporate->reset();
            $exercise = $corporate->exercise($this->dossier) ?? throw new \LogicException('2026');
            $tax = $corporate->workbench($this->dossier, $exercise, false) ?? throw new \LogicException('2026');
            self::assertSame([105_303, 0, 26_326], [$tax->result->value('XN'), $tax->tax->reducedBase, $tax->tax->tax]);
            self::assertSame([], $tax->gaps(), 'La 2058-A reprend les livres, l’impôt passé.');
            $liasse = $container->get(Liasses::class)->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The liasse of 2026.');
            foreach ($liasse->checks as $check) {
                self::assertTrue($check->holds(), $check->rule->label.' : '.$check->gap());
            }

            // 14 000,00 of December's revenue deferred to 2027 change nothing to the VAT of the month.
            $turnover = $this->fileDecemberUnderBlockingControls($this->dossier);
            self::assertSame([11_173_750, [9_125_000, -9_875_000, 1_400_000, 10_523_750]], [$turnover->accounting, array_column($turnover->steps, 'amount')]);
        });
    }

    /**
     * Filed from January to November with no gap to the books, the turnover included (step 11.2b): accounts 70 of the month,
     * less what waits for its payment, less the deferred revenue taken back, plus what was collected; Geneva and Turin on line E2 of the month they are invoiced, Turin alone on the DES.
     */
    private function checkTheVatReturns(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $states = $due = $abroad = [];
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
            $abroad[] = ($bench->computation->values['E2'] ?? null)?->toArray()['base'] ?? 0;
            foreach ($bench->checks($bench->declared()) as $check) {
                self::assertSame([0, 0], [$check->typed, $check->unread], $row['period']->label().' : '.$check->label);
            }
        }
        self::assertSame([...array_fill(0, 11, VatReturnState::Filed), VatReturnState::ToPrepare], $states);
        self::assertSame([9_270, 9_998, 8_953, 2_657, 15_235, 15_255, 16_349, 15_219, 15_209, 11_208, 10_872], $due);
        self::assertSame([15_000, 0, 0, 8_500, 6_500, 0, 8_500, 0, 6_500, 8_500, 0], $abroad);
        // Each return filed and paid by the portal's deadline, the 19th or the first working day after it.
        $late = array_filter(self::getContainer()->get(VatFilingRepository::class)->findBy(['dossier' => $this->dossier]), static fn (VatFiling $filing): bool => $filing->isLate() || $filing->getPaidOn() > $filing->getDueOn());
        self::assertSame([], array_map(static fn (VatFiling $filing): string => $filing->getNumber(), $late));
        // VAT is deducted on the invoice's date: the supplier's card says why.
        $supplier = self::getContainer()->get(ThirdPartyRepository::class)->findOneBy(['dossier' => $this->dossier, 'code' => 'F0003']) ?? throw new \LogicException('F0003');
        self::assertStringContainsString('TVA acquittée d\'après les débits', (string) $supplier->getNote());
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

    /**
     * Twenty-one payslips of the check of step 9C.10 (A11's December since 9C.10b), which recalculated the 167 of the template from the texts:
     * `tests/Service/Payroll/Engine/reference/bulletins_1486.py` reads neither the engine nor the prepared data. Gross, employee and
     * employer contributions, net social, net taxable, tax, net paid, employer's cost: to the cent.
     */
    private function checkTheIndependentPayslips(): void
    {
        $expected = [
            ['A01', '2025-12-01', ['6013.02', '1306.88', '2776.03', '4706.14', '4917.66', '614.71', '4091.43', '8789.05']],
            ['A01', '2026-08-01', ['6214.29', '1350.15', '2872.28', '4864.14', '5081.44', '635.18', '4228.96', '9086.57']],
            ['A02', '2026-03-01', ['4600.00', '1020.46', '2026.96', '3579.54', '3750.53', '367.55', '3211.99', '6626.96']],
            ['A02', '2026-12-01', ['4770.24', '1056.73', '2107.83', '3713.51', '3889.38', '381.16', '3332.35', '6878.07']],
            ['A03', '2026-07-01', ['4199.88', '940.85', '1825.05', '3259.03', '3418.54', '252.97', '3006.06', '6024.93']],
            ['A04', '2026-08-01', ['4392.86', '980.06', '1926.05', '3412.80', '3577.85', '246.87', '3165.93', '6318.91']],
            ['A05', '2026-04-01', ['3186.81', '687.12', '1144.64', '2499.69', '2363.22', '101.62', '2398.07', '4331.45']],
            ['A05', '2026-08-01', ['3250.54', '718.35', '1235.34', '2532.19', '2531.00', '108.83', '2423.36', '4485.88']],
            ['A06', '2026-09-01', ['1920.00', '450.50', '547.45', '1469.50', '1563.11', '0.00', '1469.50', '2467.45']],
            ['A06', '2026-12-01', ['2454.55', '564.64', '718.09', '1889.91', '1998.99', '61.97', '1827.94', '3172.64']],
            ['A07', '2026-07-01', ['2851.77', '646.02', '979.73', '2205.75', '2325.50', '130.23', '2075.52', '3831.50']],
            ['A08', '2026-05-01', ['2413.73', '538.94', '596.44', '1874.79', '1876.16', '71.29', '1803.50', '3010.17']],
            ['A09', '2026-10-01', ['1108.99', '276.02', '244.84', '832.97', '902.80', '26.18', '806.79', '1353.83']],
            ['A09', '2026-11-01', ['1577.19', '375.41', '334.10', '1201.78', '1285.02', '37.27', '1164.51', '1911.29']],
            ['A10', '2026-08-01', ['2785.72', '631.99', '935.47', '2153.73', '2271.59', '106.76', '2046.97', '3721.19']],
            ['A11', '2026-08-01', ['1885.71', '440.91', '501.93', '1444.80', '1536.88', '13.83', '1430.97', '2387.64']],
            ['A11', '2026-12-01', ['1825.14', '428.07', '449.09', '1397.07', '1487.42', '13.39', '1383.68', '2274.23']],
            ['A12', '2026-06-01', ['1867.02', '436.02', '172.40', '1431.00', '1522.51', '0.00', '1431.00', '2039.42']],
            ['A13', '2026-06-01', ['1601.25', '19.03', '75.84', '1582.22', '0.00', '0.00', '1582.22', '1677.09']],
            ['A13', '2026-12-01', ['1746.82', '36.69', '83.97', '1710.13', '0.00', '0.00', '1710.13', '1830.79']],
            ['A14', '2026-04-01', ['4100.00', '918.81', '1772.60', '3181.19', '3337.84', '270.37', '2910.82', '5872.60']],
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
