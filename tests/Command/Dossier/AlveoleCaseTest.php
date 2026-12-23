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
use App\Repository\Sales\SalesDocumentRepository;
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
 * The engineering office's case `fixtures/cases/alveole/` (step 9C.5), an IDCC 1486 firm at 31/03/2026, against the
 * figures prepared for it (`operations-2026.md`): VAT on receipts with retentions, services invoiced abroad, three
 * modalities of working time, an apprentice paid by the branch agreement.
 */
final class AlveoleCaseTest extends KernelTestCase
{
    private Dossier $dossier;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
        $tester = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-22 10:00'), new DossierCases(\dirname(__DIR__, 3).'/fixtures/cases')));
        self::assertSame(Command::SUCCESS, $tester->execute(['--case' => 'alveole']), $tester->getDisplay());
        foreach ($container->get(DossierRepository::class)->findCommonTemplates() as $template) {
            if ('Alvéole Ingénierie, à-nouveaux 2026' === $template->getLibraryTitle()) {
                $this->dossier = $template;
            }
        }
    }

    public function testItsBooksAreThoseOfTheCase(): void
    {
        $this->within(function (): void {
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
            self::assertSame([65_649_975], $openings, 'La balance d’ouverture du cas : 656 499,75.');

            // The balances at 31/01/2026 the case gives, but the bank: 137 915,68 there, 108,07 more of December's
            // contributions and 0,69 more of A13's net paid here. February and March: this step's own.
            $expected = [
                '2026-01' => ['512100' => 13_780_692, '512200' => 4_130_220, '411000' => 15_222_044, '411700' => 1_447_500, '419100' => -700_000, '401000' => -6_421_800, '445800' => -2_526_250, '445510' => -927_029, '421000' => 0],
                '2026-02' => ['512100' => 14_037_222, '512200' => 4_029_420, '411000' => 13_813_256, '411700' => 1_725_000, '419100' => 0, '401000' => -6_512_856, '445800' => -2_477_500, '445510' => -999_774, '421000' => 0],
                '2026-03' => ['512100' => 13_657_705, '512200' => 3_328_620, '411000' => 16_368_000, '411700' => 1_950_000, '419100' => 0, '401000' => -6_872_856, '445800' => -3_053_000, '421000' => 0],
            ];
            foreach ($expected as $end => $accounts) {
                foreach ($accounts as $account => $balance) {
                    self::assertSame($balance, $balances[$end][$account], $end.' '.$account);
                }
            }
            $anomalies = [];
            foreach (self::getContainer()->get(CoherenceReader::class)->read($this->dossier)->results as $result) {
                $anomalies[$result->key->name] = \count($result->anomalies);
            }
            // The holidays provided for in 2025 and taken back on 01/01 (641200).
            self::assertSame(['Balances' => 1], array_filter($anomalies));
        });
    }

    public function testItsVatReturnsOfJanuaryAndFebruaryAreThoseOfTheCase(): void
    {
        $this->within(function (): void {
            $returns = self::getContainer()->get(VatReturns::class);
            // Taxable receipts, services outside France (Genève 8 500,00 and Turin 6 500,00 in January), then the VAT.
            foreach (['2026-01-01' => [109_750, 15_000, 21_950, 12_680, 9_270], '2026-02-01' => [112_938, 0, 22_588, 12_590, 9_998]] as $start => $expected) {
                $bench = $returns->workbench($this->dossier, $returns->period($this->dossier, new \DateTimeImmutable($start)));
                $lines = [];
                foreach ($bench->computation->values as $line => $value) {
                    $lines['L'.$line] = $value->toArray();
                }
                self::assertSame($expected, [$lines['LA1']['base'], $lines['LE2']['base'] ?? 0, $lines['L16']['tax'], $lines['L23']['tax'], $lines['L28']['tax']], $start);
                self::assertSame([], $bench->reading->drafts, $start);
                self::assertSame(0, array_sum(array_map(static fn ($entry): int => $entry->tax, $bench->reading->apart)), $start);
            }
            // The services declaration: Turin alone, Genève is outside the Union.
            $declared = [];
            foreach ($returns->servicesDeclaration($this->dossier) as $month) {
                $declared[$month->month->format('Y-m')] = [\count($month->rows), $month->total];
            }
            self::assertSame(['2026-01' => [1, 650_000]], $declared);
        });
    }

    public function testThePayrollOfJanuaryIsThatOfTheCaseAndNobodyIsUnderAMinimum(): void
    {
        $this->within(function (): void {
            $book = self::getContainer()->get(PayslipBook::class);
            $plan = $book->plan($this->dossier);
            $january = [];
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
            self::assertSame(4 * 13, $validated);
            // The amounts prepared, but A13: 1 578,30 where the case says 1 577,61 (0,69 of CSG and CRDS on the
            // employer's provident share, which an apprentice's contract of 2024 does not bear here).
            self::assertSame([
                'A01' => [580_000, 394_292], 'A02' => [460_000, 321_199], 'A03' => [405_000, 289_741], 'A04' => [410_000, 295_088],
                'A05' => [290_000, 213_992], 'A07' => [275_000, 200_132], 'A08' => [230_000, 170_099], 'A09' => [215_000, 160_320],
                'A10' => [260_000, 190_904], 'A11' => [176_000, 133_373], 'A12' => [184_500, 141_364], 'A13' => [160_125, 157_830],
                'A14' => [410_000, 291_082],
            ], $january);
        });
    }

    /** Its situation of March is a sales document whose VAT waits for the payment (`vat_on_receipts` of sales.yaml). */
    public function testItsLastSituationIsAnInvoiceWithItsVatOnReceipts(): void
    {
        $this->within(function (): void {
            $invoices = self::getContainer()->get(SalesDocumentRepository::class)->findBy(['number' => 'FV-2026-0057']);
            self::assertCount(1, $invoices);
            self::assertTrue($invoices[0]->isVatOnReceipts());
        });
    }

    public function testItIsCopiedWhole(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $copy = new Dossier(DossierKind::Snapshot, DossierFixtures::company('Autre bureau d’études'), new \DateTimeImmutable('2026-03-31'), null, null, new \DateTimeImmutable('2026-12-22 10:30'), null);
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
