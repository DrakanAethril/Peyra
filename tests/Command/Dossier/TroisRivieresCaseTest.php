<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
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
 * The accountants' case `fixtures/cases/trois-rivieres/` (step 9B.5), an IDCC 787 firm at 31/03/2026, against the
 * figures prepared for it (`operations-2026.md`), and the overtime of February and March (T06, T07) at the convention's
 * 10 % (step 9B.5b).
 */
final class TroisRivieresCaseTest extends KernelTestCase
{
    private Dossier $dossier;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-22 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'trois-rivieres']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Expertise Trois Rivières, à-nouveaux 2026' === $template->getLibraryTitle()) {
                $this->dossier = $template;
            }
        }
    }

    public function testItsBooksAreThoseOfTheCase(): void
    {
        $this->within(function (): void {
            $entries = self::getContainer()->get(EntryRepository::class)->findBy([], ['id' => 'ASC']);
            $openings = [];
            $january = [];
            foreach ($entries as $entry) {
                self::assertSame($entry->totalDebit()->cents, $entry->totalCredit()->cents, (string) $entry->getDocument());
                if ('2026-01-01' === $entry->getEntryDate()->format('Y-m-d') && 'AN' === $entry->getJournal()->getCode()) {
                    $openings[] = $entry->totalDebit()->cents;
                }
                if ('2026-01' === $entry->getEntryDate()->format('Y-m')) {
                    self::addLines($january, $entry);
                }
            }
            self::assertSame([42_538_607], $openings, 'La balance d’ouverture du cas : 425 386,07.');

            // The balances at 31/01/2026 the case gives, but the bank: 69 636,67 there, 0,04 more of T05's net paid here.
            foreach (['512100' => 6_963_663, '512200' => 1_801_742, '411000' => 1_414_632, '401000' => -859_632, '445800' => -316_700, '445510' => -1_321_591, '421000' => 0] as $account => $balance) {
                self::assertSame($balance, $january[$account], (string) $account);
            }
            $anomalies = [];
            foreach (self::getContainer()->get(CoherenceReader::class)->read($this->dossier)->results as $result) {
                $anomalies[$result->key->name] = \count($result->anomalies);
            }
            // The holidays provided for in 2025 and taken back on 01/01 (641200), and the advance of a customer.
            self::assertSame(['Balances' => 1, 'ThirdPartyBalances' => 1], array_filter($anomalies));
        });
    }

    public function testItsVatReturnsOfJanuaryAndFebruaryAreThoseOfTheCase(): void
    {
        $this->within(function (): void {
            $returns = self::getContainer()->get(VatReturns::class);
            foreach (['2026-01-01' => [80_175, 16_035, 2_819, 13_216], '2026-02-01' => [74_225, 14_845, 2_912, 11_933]] as $start => [$base, $collected, $deductible, $due]) {
                $bench = $returns->workbench($this->dossier, $returns->period($this->dossier, new \DateTimeImmutable($start)));
                $lines = [];
                foreach ($bench->computation->values as $line => $value) {
                    $lines['L'.$line] = $value->toArray();
                }
                self::assertSame([$base, $collected, $deductible, $due], [$lines['LA1']['base'], $lines['L16']['tax'], $lines['L23']['tax'], $lines['L28']['tax']], $start);
                self::assertSame([], $bench->reading->drafts, $start);
                // No tax is left aside; the prepaid fees taken back on 01/01 carry none.
                // Nothing set apart: not even January's reversal of the fees deferred on 31/12 (EXT-2026-04, 487000 to 706100).
                self::assertSame([], $bench->reading->apart, $start);
            }
        });
    }

    public function testThePayrollOfJanuaryIsThatOfTheCaseAndNobodyIsUnderAMinimum(): void
    {
        $this->within(function (): void {
            $book = self::getContainer()->get(PayslipBook::class);
            $plan = $book->plan($this->dossier);
            $january = [];
            $overtime = [];
            $faults = [];
            $validated = 0;
            foreach (self::getContainer()->get(EmployeeRepository::class)->findBy(['dossier' => $this->dossier], ['registrationNumber' => 'ASC']) as $employee) {
                foreach (self::getContainer()->get(MonthlyPayslipRepository::class)->findOfEmployee($employee) as $payslip) {
                    $result = $book->resultOf($payslip)['payslip'];
                    self::assertNotNull($result);
                    $validated += $payslip->isValidated() ? 1 : 0;
                    if ('2026-01' === $payslip->getMonth()->format('Y-m')) {
                        $january[$employee->getRegistrationNumber()] = [$result->gross->cents, $result->totals->netPay->cents];
                    }
                    if (null !== $result->row('1101')) {
                        $overtime[$employee->getRegistrationNumber().' '.$payslip->getMonth()->format('Y-m')] = [$result->row('1101')->employeeAmount->cents, $result->row('1100')?->employeeAmount->cents, $result->gross->cents];
                    }
                    $elements = PayslipElements::fromArray($payslip->getElements());
                    $check = $book->entryCheck($employee, $payslip->getMonth(), $elements, PayslipAdjustments::fromArray($payslip->getAdjustments()), $result, $plan, null);
                    foreach ($book->controls($employee, $payslip->getMonth(), $elements, $result, $check)->items as $item) {
                        if (PayslipControls::FAULT === $item['tone']) {
                            $faults[] = $employee->getRegistrationNumber().' '.$payslip->getMonth()->format('Y-m').' : '.$item['text'];
                        }
                    }
                }
            }
            self::assertSame([], $faults);
            self::assertSame(10 + 3 * 11, $validated);
            // T06: 2 200,00 ÷ 151,67 = 14,5052; × 1,10 = 15,9557; 10 h = 159,56, 12 h = 191,47; 2 h at 18,1315 = 36,26.
            // T07: 2 650,00 ÷ 151,67 = 17,4721; × 1,10 = 19,2193; 8 h = 153,75, 12 h = 230,63; its seniority bonus, 159,79, then 164,43 from March.
            self::assertSame([
                'T06 2026-02' => [15_956, null, 235_956], 'T06 2026-03' => [19_147, 3_626, 242_773],
                'T07 2026-02' => [15_375, null, 296_354], 'T07 2026-03' => [23_063, null, 304_506],
            ], $overtime);
            // The amounts prepared, but T05: 1 677,73 where the case says 1 677,69 (withholding tax, no more than the
            // contract's, on hours exempt from income tax).
            self::assertSame([
                'T01' => [439_587, 303_378], 'T02' => [397_783, 281_709], 'T03' => [334_392, 241_163], 'T04' => [295_000, 216_663],
                'T05' => [220_459, 167_773], 'T06' => [220_000, 163_938], 'T07' => [280_979, 205_523], 'T08' => [225_979, 166_098],
                'T09' => [136_383, 103_662], 'T10' => [158_780, 121_243], 'T11' => [78_390, 77_875],
            ], $january);
        });
    }

    public function testItIsCopiedWhole(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $copy = new Dossier(DossierKind::Snapshot, DossierFixtures::company('Autre cabinet'), new \DateTimeImmutable('2026-03-31'), null, null, new \DateTimeImmutable('2026-12-22 10:30'), null);
        $entityManager->persist($copy);
        $entityManager->flush();

        $container->get(DossierCopier::class)->copy($this->dossier, $copy, CopyKind::Snapshot);

        $export = new CanonicalDossierExport($container->get(Connection::class), $container->get(CopyPlan::class), $container->get(DossierCopier::class));
        self::assertSame($export->of($this->dossier), $export->of($copy));
    }

    private function within(callable $reading): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, $reading);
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
