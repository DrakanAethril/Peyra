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
 * The hotel and restaurant's case `fixtures/cases/hautes-fourmes/` (step 9D.A), an IDCC 1979 firm at 31/03/2026, against the figures
 * prepared for it (`operations-2026.md`): VAT at three rates on debits, a tourist tax that is no turnover, a commission of a foreign
 * platform, vouchers waiting for their refund, food and drinks counted each month, thirty-nine hours a week with meals. One test: the
 * installation is what takes the time.
 */
final class HautesFourmesCaseTest extends KernelTestCase
{
    private Dossier $dossier;

    public function testItsFirstQuarterIsThatOfTheCase(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-24 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-24 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'hautes-fourmes']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Auberge des Hautes-Fourmes, à-nouveaux 2026' === $template->getLibraryTitle()) {
                $this->dossier = $template;
            }
        }
        $container->get(DossierContext::class)->within($this->dossier, function (): void {
            $this->checkTheBooks();
            $this->checkTheVatReturns();
            $this->checkThePayroll();
            $this->checkTheLunchLeftToPost();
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
        self::assertSame([57_048_727], $openings, 'La balance d’ouverture du cas : 570 487,27.');

        // January: the case's own, but the bank: 534,51 more, the net salaries paid less for the absence of the closure taken off at the
        // month's real hours (checkThePayroll()). 445670 is the VAT credit of the case, 1 496,24. February and March: this step's own.
        $expected = [
            '2026-01' => ['512100' => 2_368_007, '512200' => 994_200, '530000' => 40_000, '411000' => 203_400, '401000' => -913_200, '419100' => -483_120, '467100' => -6_400, '445670' => 149_624, '310000' => 540_000, '370000' => 2_092_000, '421000' => 0],
            '2026-02' => ['512100' => 1_738_220, '512200' => 643_000, '530000' => 183_942, '411000' => 380_160, '401000' => -2_149_586, '467100' => -34_700, '445510' => -15_389, '511210' => 70_000, '511220' => 356_980, '511230' => 89_245, '511600' => 246_617, '421000' => 0],
            '2026-03' => ['512100' => 308_994, '512200' => 604_800, '530000' => 234_639, '411000' => 208_000, '401000' => -2_004_186, '467100' => -65_100, '310000' => 698_000, '370000' => 2_395_000, '421000' => 0],
        ];
        foreach ($expected as $end => $accounts) {
            foreach ($accounts as $account => $balance) {
                self::assertSame($balance, $balances[$end][$account], $end.' '.$account);
            }
        }
        // The cards of the cellar and the cold room are worth what the books hold: 6 980,00 and 23 950,00 counted on 31/03.
        $stock = array_sum(array_map(static fn (StockLine $line): int => $line->position->value->cents, self::getContainer()->get(StockReader::class)->state($this->dossier, $this->dossier->getDossierDate())));
        self::assertSame(3_093_000, $stock);

        $anomalies = [];
        foreach (self::getContainer()->get(CoherenceReader::class)->read($this->dossier)->results as $result) {
            $anomalies[$result->key->name] = \count($result->anomalies);
        }
        // 641200, credited by the reversal of 2025's paid leave; four customers whose deposits are held (419100); the Z ticket n° 53 the
        // students post. A brewer's invoice at two rates is none.
        self::assertSame(['Balances' => 1, 'ThirdPartyBalances' => 4, 'Documents' => 1], array_filter($anomalies));
    }

    /** By rate: 10 %, 20 %, 5,5 %, the platform's commission on line A3; the tourist tax is on none. January ends on a credit. */
    private function checkTheVatReturns(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $read = [];
        foreach (['2026-01-01', '2026-02-01'] as $start) {
            $bench = $returns->workbench($this->dossier, $returns->period($this->dossier, new \DateTimeImmutable($start)));
            foreach (['A1', 'A3', '08', '9B', '09', '16', '20', '25', '28'] as $line) {
                $value = $bench->computation->values[$line];
                $read[$start][$line] = $value->base ?? $value->tax;
            }
            self::assertSame([], $bench->reading->drafts, $start);
            foreach ($bench->checks($bench->computation->values) as $check) {
                self::assertTrue($check->isOk(), $start.' : '.$check->label);
            }
        }
        self::assertSame([
            // January: 12 853,20 of turnover, the two deposits received (1 478,40 and 1 522,80) included; credit of 1 496.
            '2026-01-01' => ['A1' => 12_853, 'A3' => 928, '08' => 2_706, '9B' => 10_839, '09' => 236, '16' => 1_638, '20' => 3_134, '25' => 1_496, '28' => 0],
            '2026-02-01' => ['A1' => 43_301, 'A3' => 122, '08' => 5_362, '9B' => 37_751, '09' => 310, '16' => 4_864, '20' => 3_215, '25' => 0, '28' => 1_649],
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
                self::assertNotNull($result->row('2052'), $employee->getRegistrationNumber().' : la prévoyance de branche.');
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
        self::assertSame(4 * 12, $validated);
        ksort($gross);
        ksort($net);
        ksort($employer);
        // The amounts prepared, but January: 27 267,79 and 20 868,95 there, where the closure is taken off
        // at the average hour (169 h); the platform's default is the month's real hours, 21 working days of 7,80 h. 695,18 of gross, by hand:
        // the salaries of the eleven ÷ 163,80 less the same ÷ 169, times their hours of leave.
        self::assertSame(['2025-12' => 2_686_676, '2026-01' => 2_657_261, '2026-02' => 2_648_051, '2026-03' => 2_664_311], $gross);
        self::assertSame(['2025-12' => 1_883_533, '2026-01' => 2_033_444, '2026-02' => 1_864_962, '2026-03' => 1_871_506], $net);
        self::assertSame(['2025-12' => 533_909, '2026-01' => 520_145, '2026-02' => 500_051, '2026-03' => 515_981], $employer);
    }

    /** The business lunch of 26/03 is an invoice validated whose entry the students post. */
    private function checkTheLunchLeftToPost(): void
    {
        $invoice = self::getContainer()->get(EntityManagerInterface::class)->getRepository(SalesDocument::class)->findOneBy(['dossier' => $this->dossier, 'number' => 'FV-2026-0003']) ?? throw new \LogicException('FV-2026-0003');
        self::assertSame([148_760, null], [$invoice->getTotals()->includingTax->cents, $invoice->getEntry()]);
    }

    private function checkTheCopy(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $copy = new Dossier(DossierKind::Snapshot, DossierFixtures::company('Autre auberge'), new \DateTimeImmutable('2026-03-31'), null, null, new \DateTimeImmutable('2026-12-24 10:30'), null);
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
