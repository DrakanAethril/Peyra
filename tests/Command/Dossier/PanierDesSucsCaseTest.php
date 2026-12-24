<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Sales\SalesDocument;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Accounting\Control\CoherenceReader;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Inventory\Stock\StockLine;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Tax\Vat\VatReturns;
use App\Tests\Support\CanonicalDossierExport;
use App\Tests\Support\DossierFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The food retailer's case `fixtures/cases/panier-des-sucs/` (step 9E.C), an IDCC 2216 firm at 31/03/2026, against the figures prepared
 * for it (`operations-2026.md`): till reports by department at three rates, cards, cheques and vouchers waiting for the bank, the
 * cooperative's statements, returnable crates, goods counted each month, a paid break on top of the hours worked, a manager
 * paid by the day. One test: the installation is what takes the time.
 */
final class PanierDesSucsCaseTest extends KernelTestCase
{
    private Dossier $dossier;

    public function testItsFirstQuarterIsThatOfTheCase(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-24 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-24 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'panier-des-sucs']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Le Panier des Sucs, à-nouveaux 2026' === $template->getLibraryTitle()) {
                $this->dossier = $template;
            }
        }
        $container->get(DossierContext::class)->within($this->dossier, function (): void {
            $this->checkTheBooks();
            $this->checkTheVatReturns();
            $this->checkThePayroll();
            $this->checkTheInvoiceLeftToPost();
        });
        $this->checkTheCopy();
    }

    private function checkTheBooks(): void
    {
        $openings = [];
        $balances = ['2026-01' => [], '2026-02' => [], '2026-03' => []];
        foreach (self::getContainer()->get(EntryRepository::class)->findBy([], ['id' => 'ASC']) as $entry) {
            self::assertSame($entry->totalDebit()->cents, $entry->totalCredit()->cents, (string) $entry->getDocument());
            $month = $entry->getEntryDate()->format('Y-m');
            if ('AN' === $entry->getJournal()->getCode() && '2026-01' === $month) {
                $openings[] = $entry->totalDebit()->cents;
            }
            foreach (array_keys($balances) as $end) {
                if ($month >= '2026-01' && $month <= $end) {
                    self::addLines($balances[$end], $entry);
                }
            }
        }
        self::assertSame([88_685_760], $openings, 'La balance d’ouverture du cas : 886 857,60.');

        // January: the case's own, to the cent (operations-2026.md, 2.5). February and March: this step's own.
        $expected = [
            '2026-01' => [
                '512100' => 1_444_221, '512200' => 3_123_500, '530000' => 913_721, '511600' => 2_563_919, '511210' => 90_919, '511230' => 967_684, '411000' => 2_635_268, '401000' => -11_436_910,
                '409600' => 52_200, '409800' => 0, '408100' => 0, '421000' => 0, '431000' => -722_138, '437100' => -134_223, '437200' => -63_800, '437300' => -16_092, '442100' => -49_287,
                '445510' => -284_315, '445860' => 0, '370000' => 8_840_000, '397000' => -218_000, '428200' => 0, '164100' => -1_852_029, '486000' => 0,
            ],
            '2026-02' => ['512100' => 6_030_009, '512200' => 3_122_000, '530000' => 975_005, '511600' => 2_769_659, '511210' => 98_215, '511230' => 1_079_459, '411000' => 1_888_943, '401000' => -15_369_214, '409600' => 52_200, '421000' => 0, '431000' => -722_137, '445510' => -166_128, '370000' => 9_010_000, '164100' => -1_720_666],
            '2026-03' => ['512100' => 4_691_458, '512200' => 2_929_250, '530000' => 404_339, '511600' => 853_848, '511210' => 30_278, '511230' => 903_082, '411000' => 1_873_992, '401000' => -15_131_084, '409600' => 52_200, '421000' => 0, '431000' => -753_890, '445510' => 0, '370000' => 9_160_000, '164100' => -1_589_161],
        ];
        foreach ($expected as $end => $accounts) {
            foreach ($accounts as $account => $balance) {
                self::assertSame($balance, $balances[$end][$account], $end.' '.$account);
            }
        }
        // The cards of the fourteen families are worth what the books hold: 91 600,00 counted on 31/03.
        $stock = array_sum(array_map(static fn (StockLine $line): int => $line->position->value->cents, self::getContainer()->get(StockReader::class)->state($this->dossier, $this->dossier->getDossierDate())));
        self::assertSame(9_160_000, $stock);

        $anomalies = [];
        foreach (self::getContainer()->get(CoherenceReader::class)->read($this->dossier)->results as $result) {
            $anomalies[$result->key->name] = \count($result->anomalies);
        }
        // 609700, debited by the reversal of 2025's discount until its credit note is entered, and 641200, credited by that of the paid leave;
        // the week no. 12, which the students post.
        self::assertSame(['Balances' => 2, 'Documents' => 1], array_filter($anomalies));
    }

    /** By rate: 5,5 %, 10 %, 20 %. January's return is the case's, to the euro of the form. */
    private function checkTheVatReturns(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $read = [];
        foreach (['2026-01-01', '2026-02-01'] as $start) {
            $bench = $returns->workbench($this->dossier, $returns->period($this->dossier, new \DateTimeImmutable($start)));
            foreach (['A1', '08', '9B', '09', '16', '20', '28'] as $line) {
                $value = $bench->computation->values[$line];
                $read[$start][$line] = $value->base ?? $value->tax;
            }
            self::assertSame([], $bench->reading->drafts, $start);
            foreach ($bench->checks($bench->computation->values) as $check) {
                self::assertTrue($check->isOk(), $start.' : '.$check->label);
            }
        }
        self::assertSame([
            // January: 182 532,66 of turnover, 2 843,15 to pay, each line of the form rounded to the euro.
            '2026-01-01' => ['A1' => 182_533, '08' => 34_874, '9B' => 8_477, '09' => 139_181, '16' => 15_478, '20' => 12_634, '28' => 2_844],
            '2026-02-01' => ['A1' => 183_385, '08' => 34_107, '9B' => 8_503, '09' => 140_775, '16' => 15_414, '20' => 13_753, '28' => 1_661],
        ], $read);
    }

    private function checkThePayroll(): void
    {
        $book = self::getContainer()->get(PayslipBook::class);
        $plan = $book->plan($this->dossier);
        $gross = $net = $employer = $faults = [];
        $validated = 0;
        foreach (self::getContainer()->get(EmployeeRepository::class)->findBy(['dossier' => $this->dossier], ['registrationNumber' => 'ASC']) as $employee) {
            foreach (self::getContainer()->get(MonthlyPayslipRepository::class)->findOfEmployee($employee) as $payslip) {
                $result = $book->resultOf($payslip)['payslip'];
                self::assertNotNull($result);
                $validated += $payslip->isValidated() ? 1 : 0;
                $month = $payslip->getMonth()->format('Y-m');
                $gross[$month] = ($gross[$month] ?? 0) + $result->gross->cents;
                $net[$month] = ($net[$month] ?? 0) + $result->totals->netPay->cents;
                $employer[$month] = ($employer[$month] ?? 0) + $result->totals->employerContributions->cents;
                // The break, 5 % of the hours worked, on every payslip but the manager's, whose year is counted in days.
                self::assertSame('P01' !== $employee->getRegistrationNumber(), null !== $result->row('1050'), $employee->getRegistrationNumber().' '.$month.' : la pause payée.');
                $elements = PayslipElements::fromArray($payslip->getElements());
                $check = $book->entryCheck($employee, $payslip->getMonth(), $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result, $plan, null);
                foreach ($book->controls($employee, $payslip->getMonth(), $elements, $result, $check)->items as $item) {
                    if (PayslipControls::FAULT === $item['tone']) {
                        $faults[] = $employee->getRegistrationNumber().' '.$month.' : '.$item['text'];
                    }
                }
            }
        }
        self::assertSame([], $faults);
        // Twelve from December 2025 to February, thirteen in March with P09.
        self::assertSame(49, $validated);
        ksort($gross);
        ksort($net);
        ksort($employer);
        // The amounts prepared, to the cent.
        self::assertSame(['2025-12' => 4_275_537, '2026-01' => 2_351_566, '2026-02' => 2_351_566, '2026-03' => 2_478_590], $gross);
        self::assertSame(['2025-12' => 3_280_594, '2026-01' => 1_788_402, '2026-02' => 1_788_402, '2026-03' => 1_885_772], $net);
        self::assertSame(['2025-12' => 1_633_058, '2026-01' => 422_376, '2026-02' => 422_375, '2026-03' => 436_250], $employer);
    }

    /** The golf's deliveries of March are an invoice validated whose entry the students post. */
    private function checkTheInvoiceLeftToPost(): void
    {
        $invoice = self::getContainer()->get(EntityManagerInterface::class)->getRepository(SalesDocument::class)->findOneBy(['dossier' => $this->dossier, 'number' => 'FV-2026-0028']) ?? throw new \LogicException('FV-2026-0028');
        self::assertSame([113_865, null], [$invoice->getTotals()->includingTax->cents, $invoice->getEntry()]);
    }

    private function checkTheCopy(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $copy = new Dossier(DossierKind::Snapshot, DossierFixtures::company('Autre supérette'), new \DateTimeImmutable('2026-03-31'), null, null, new \DateTimeImmutable('2026-12-24 10:30'), null);
        $entityManager->persist($copy);
        $entityManager->flush();

        $container->get(DossierCopier::class)->copy($this->dossier, $copy, CopyKind::Snapshot);

        $export = new CanonicalDossierExport($container->get(Connection::class), $container->get(CopyPlan::class), $container->get(DossierCopier::class));
        self::assertSame($export->of($this->dossier), $export->of($copy));
    }

    /** @param array<array-key, int> $balances */
    private static function addLines(array &$balances, Entry $entry): void
    {
        foreach ($entry->getLines() as $line) {
            $number = $line->getAccount()->getNumber();
            $balances[$number] = ($balances[$number] ?? 0) + $line->getDebit()->cents - $line->getCredit()->cents;
        }
    }
}
