<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\DemoInstallCommand;
use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Payroll\AbsenceMethod;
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
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Service\Tax\Vat\VatReturns;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The second template of the case `fixtures/cases/trois-rivieres/` (step 9B.6): April to December 2026 in the books at
 * 31/12, before the inventory. The bank balances and the payroll amounts are the engine's; their gaps to the prepared
 * figures are explained in the case's LISEZ-MOI.
 */
final class TroisRivieresYearTest extends KernelTestCase
{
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

            // Every return of January to November filed, with no gap to the books. The turnover line is left out: the
            // firm is on the collections basis, its CA3 takes what was collected, not the accounts 70.
            $returns = $container->get(VatReturns::class);
            $states = [];
            $due = [];
            foreach ($returns->periods($this->dossier) as $row) {
                $states[] = $row['state'];
                if (VatReturnState::Filed !== $row['state']) {
                    continue;
                }
                $due[] = $row['due'];
                $bench = $returns->workbench($this->dossier, $row['period']);
                foreach ($bench->checks($bench->declared()) as $check) {
                    if (!str_starts_with($check->label, 'Chiffre d’affaires') && !str_starts_with($check->label, 'Chiffre d\'affaires')) {
                        self::assertSame(0, $check->typed + $check->unread, $row['period']->label().' : '.$check->label);
                    }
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

            // The banks at 31/12: the case targets 133 147,07 and 9 369,61 (the gaps are in its LISEZ-MOI).
            self::assertSame(13_032_727, $this->balance('512100'));
            self::assertSame(923_661, $this->balance('512200'));
            $statements = $container->get(BankStatementRepository::class)->findBy([]);
            self::assertCount(24, $statements);
            self::assertSame([], array_filter($statements, static fn ($statement): bool => !$statement->isReconciled()));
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
