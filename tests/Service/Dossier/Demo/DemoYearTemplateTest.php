<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Finance\FinancialAnalysisRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Statement\PaidLeaveProvisions;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
use App\Tests\Support\ChecksTheBudget;
use App\Tests\Support\FilesDecemberVat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The demonstration's second template, « Vasseur, exercice 2026 » (review 3.9): the whole exercise in the
 * books at 31/12/2026, before the inventory, holding together - the figures written by hand from the
 * scenario (operations-2026.md: the Crédit Coopératif at 12 480,50 on 31/10 and 10 409,70 on 30/11, the CA3
 * of November 48 600 / 6 200 / 1 200 / 5 184 / 3 956, the allocation of 36 425,00), the balance sheet
 * balanced, every return of January to November filed with no gap to the books, both banks reconciled to
 * December; then the mission « Travaux d'inventaire et clôture » played to the end: the liasse takes the
 * balance up, the result of the balance sheet is the income statement's.
 */
final class DemoYearTemplateTest extends KernelTestCase
{
    use ChecksTheBudget;
    use FilesDecemberVat;

    private Dossier $dossier;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-29 08:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installYearTemplate('test', new \DateTimeImmutable('2026-11-29 08:00'));
        $this->dossier = $installer->findYearTemplate() ?? throw new \LogicException('The year template is installed.');
    }

    public function testTheWholeExerciseHoldsTogether(): void
    {
        self::assertSame('2026-12-31', $this->dossier->getDossierDate()->format('Y-m-d'));
        self::assertSame('Vasseur, exercice 2026', $this->dossier->getLibraryTitle());
        self::assertSame(TemplateLevel::Second, $this->dossier->getLibraryLevel());
        self::assertNotSame($this->dossier, self::getContainer()->get(DemoInstaller::class)->findTemplate(), 'Le premier trimestre est un autre modèle.');

        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            self::assertSame([], self::getContainer()->get(EntryRepository::class)->findDrafts(), 'Tout est validé au 31/12.');

            // The budget of the two product lines. By hand: 254 490,00 of sales less 50 373,74 of materials bought, 7 569,02 taken from
            // the stocks, 40 000,00, 117 600,00, 10 650,00 (12 x 700,00 and 9 x 250,00) and 516,00 = 27 781,24, less 25 % of tax.
            $this->assertTheBudget(['sales' => 25_449_000, 'net' => 2_083_593, 'payables' => 1_162_174, 'liabilities' => 4_142_879, 'depreciation' => 1_065_000, 'closingCash' => 12_073_970, 'lowestCash' => 6_793_644], 756_902);

            // The Crédit Coopératif of mock-up 2.
            self::assertSame(1_248_050, $this->balance('512100', '2026-10-31'));
            self::assertSame(1_040_970, $this->balance('512100', '2026-11-30'));
            // The allocation of 2025 (AFFRES): 120000 balanced, 10 000 to the reserves, 2 425 carried, 24 000 of dividends paid.
            self::assertSame(0, $this->balance('120000', '2026-06-30'));
            self::assertSame(-10_150_000, $this->balance('106800', '2026-12-31'));
            self::assertSame(-629_535, $this->balance('110000', '2026-12-31'));
            self::assertSame(0, $this->balance('457000', '2026-12-31'));
            // The van sold on 30/06 and paid on 10/07.
            self::assertSame(0, $this->balance('462000', '2026-12-31'));

            $reading = self::getContainer()->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated);
            self::assertTrue($reading->isAvailable());
            self::assertTrue($reading->report()->isBalanced(), 'Le bilan s’équilibre.');
            self::assertTrue($reading->report()->netResult()->amount->isPositive());

            // Every return of January to November filed, paid, with no gap to the books but the rounding.
            $returns = self::getContainer()->get(VatReturns::class);
            $filings = self::getContainer()->get(VatFilings::class);
            $states = [];
            foreach ($returns->periods($this->dossier) as $row) {
                $states[] = $row['state'];
                if (VatReturnState::Filed !== $row['state']) {
                    continue;
                }
                $bench = $returns->workbench($this->dossier, $row['period']);
                self::assertSame([], $bench->checks($bench->declared())[0]->steps, 'On debits, the turnover is the accounts 70 themselves.');
                self::assertSame([], $bench->doubts(), 'Nothing to check in a right year.');
                foreach ($bench->checks($bench->declared()) as $check) {
                    self::assertSame(0, $check->typed + $check->unread, $row['period']->label().' : '.$check->label);
                }
                self::assertNotNull($filings->filingOf($row['return'])?->getPaidOn() ?? ($row['due'] > 0 ? null : true), $row['period']->label());
            }
            self::assertSame([...array_fill(0, 11, VatReturnState::Filed), VatReturnState::ToPrepare], $states, 'Décembre est la mission « TVA du mois ».');
            $november = $returns->workbench($this->dossier, $returns->periods($this->dossier)[10]['period']);
            $form = $november->form;
            $declared = $november->declared();
            self::assertSame(3_956, $declared[$form->role('net_vat_due')]->tax, 'La CA3 de novembre de la maquette 3.');
            // October recalculated by the independent script (tests/Service/Tax/reference/revue_3_9.py): 08 97 861 / 19 572,
            // 9B 2 326 / 233, 20 9 270, 28 10 535.
            $october = $returns->workbench($this->dossier, $returns->periods($this->dossier)[9]['period']);
            self::assertSame(10_535, $october->declared()[$october->form->role('net_vat_due')]->tax);

            // Both banks reconciled to the end of December.
            $statements = self::getContainer()->get(BankStatementRepository::class)->findBy([]);
            self::assertCount(24, $statements);
            self::assertSame([], array_filter($statements, static fn ($statement): bool => !$statement->isReconciled()));
        });

        // The mission « Travaux d'inventaire et clôture » played (one install: it takes a while).
        $teacher = new User('uid:annee', 'prof.annee', 'Prof Année', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], new \DateTimeImmutable('2026-11-29 08:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($teacher);
        $entityManager->flush();
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function () use ($teacher): void {
            self::getContainer()->get(AnswerGestures::class)->play($this->dossier, ['dotations', 'inventory', 'corporate_tax', 'validate'], $teacher, new \DateTimeImmutable('2026-11-29 08:10'), 'year_missions.yaml');

            $reading = self::getContainer()->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated);
            self::assertTrue($reading->report()->isBalanced(), 'Le bilan s’équilibre après inventaire.');
            $corporate = self::getContainer()->get(CorporateTaxReturns::class);
            // A new request reads the books again: the tax's workbench is memoised within one.
            $corporate->reset();
            $exercise = $corporate->exercise($this->dossier) ?? throw new \LogicException('2026');
            // Recalculated by the independent script: dotations 29 002,88 (I07's 2 150,00 with its sale), reprise of
            // I05's dérogatoire 592,84, the insurance prepaid 10 710,00; the result before tax 40 054,21, so XN 40 054
            // and the tax 15 % x 40 054 = 6 008. It was 44 035,36 (XN 44 035, tax 6 759) before step 12.3: Yanis Chabert's
            // contract ended on 30/09 costs 1 934,66 less than his pay to December (17 679,80 against 19 614,46), and the
            // provision for paid leave 5 915,81 more (23 283,78 + 10 012,03 against 19 150,00 + 8 230,00), both worked out
            // apart in tests/Service/Payroll/Engine/reference/revue_12_3.py. It was 44 210,86 (XN 44 211,
            // tax 6 803) before the training contribution of the fixed-term contracts (rubrique 2655, step 9C.9c): 1 % of
            // Yanis Chabert's 1 950,00, nine payslips from April, 175,50. It was 55 459,93 (XN 55 460,
            // tax 9 615) before IDCC 3222 (step 9A.13): the payroll costs 11 249,07 more over the year - the holiday bonus
            // of August and December (art. 21), the tenth that beats the salary kept, Claire Bonnet's 1015, Kevin Brun and
            // Damien Fournier at the minima of 01/05 and 01/09 and the SMIC of 01/06, the apprentice's share of that SMIC
            // and of his second year (the last three added at review 9A.R1, 45 507,08 before), and the employer's
            // contributions on all of it (a smaller general reduction included).
            self::assertSame(2_900_288, $this->movement('6811', '2026-12-31'));
            self::assertSame(-59_284, $this->movement('7872', '2026-12-31'));
            self::assertSame(1_071_000, $this->balance('486000', '2026-12-31'));
            $tax = $corporate->workbench($this->dossier, $exercise, false) ?? throw new \LogicException('2026');
            self::assertSame(40_054, $tax->result->value('XN'));
            self::assertSame(6_008, $tax->tax->tax);
            self::assertSame([], $tax->gaps(), 'La 2058-A reprend les livres, l’impôt passé.');
            $liasse = self::getContainer()->get(Liasses::class)->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The liasse is built for the PCG 2026.');
            // The liasse takes the balance up: the result of its balance sheet is its income statement's.
            self::assertSame($liasse->value('HN'), $liasse->value('DI'), 'DI = HN : le résultat 2025 est affecté.');
            self::assertSame(intdiv($reading->report()->netResult()->amount->cents + (0 <= $reading->report()->netResult()->amount->cents ? 50 : -50), 100), $liasse->value('HN'));
            foreach ($liasse->checks as $check) {
                self::assertTrue($check->holds(), $check->rule->label.' : '.$check->gap());
            }

            // The 12 960,00 to bill of the inventory (704000, its VAT on 445870) are due when billed, not in December: a
            // right return was refused for them until step 11.2b. 94 300,60 as before the inventory.
            $turnover = $this->fileDecemberUnderBlockingControls($this->dossier);
            self::assertSame([9_430_060, [10_726_060, -1_296_000]], [$turnover->accounting, array_column($turnover->steps, 'amount')]);
        });
    }

    /**
     * The payroll of 2026 under IDCC 3222 (step 9A.13, applied from 01/01/2026): the conventional seniority bonus
     * (art. 20, annexe 1 of the agreement of 29 January 2025), the holiday bonus (art. 21, version of 19/01/2017: 20 %
     * of the paid leave pay), the minima of 01/09/2026 (agreement of 2026 on the minima); mock-up 4's net unchanged.
     * Expected amounts worked by hand from fixtures/demo/*.yaml, never read from the engine.
     */
    public function testThePayrollFollowsTheAgreement(): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            // Claire Bonnet, TAM-N5E3, hired 04/01/2010: 255,87 at 15 years against her company bonus 10 % × 2 350,00.
            self::assertSame('20.87', $this->amount($this->payslip('S002', '2026-01-01')->row('1015')?->employeeAmount));
            // Her August: 105 h of leave kept 1 626,89; the tenth of 15 510,00 + 2 585,00 + 5 × 2 605,87 = 31 124,35
            // × 17 / 30 days = 17 637,13 → 1 763,71 wins; the bonus 20 % of it.
            $august = $this->payslip('S002', '2026-08-01');
            self::assertSame(['-1626.89', '1763.71', '352.74', '3095.43'], [$this->amount($august->row('1300')?->employeeAmount), $this->amount($august->row('1310')?->employeeAmount), $this->amount($august->row('1350')?->employeeAmount), $this->amount($august->gross)]);
            // Thomas Lefèvre, N3E2: the salary kept (1 661,50) beats the tenth (29 232,00 × 17 / 30 × 10 % = 1 656,48).
            self::assertSame(['1661.50', '332.30'], [$this->amount($this->payslip('S003', '2026-08-01')->row('1310')?->employeeAmount), $this->amount($this->payslip('S003', '2026-08-01')->row('1350')?->employeeAmount)]);
            // Mock-up 4: his November net stays 1 855,22 (the mock-up's 1 855,21 is a cent off, A-VERIFIER 4.3c); the
            // gross to date takes August's bonus, 11 × 2 472,00 + 332,30 = 27 524,30, and the reduction follows.
            $november = $this->payslip('S003', '2026-11-01');
            self::assertSame(['2472.00', '1855.22', '27524.30', '-436.23'], [$this->amount($november->gross), $this->amount($november->totals->netPay), $this->amount($november->yearToDate->gross), $this->amount($november->row('2900')?->employerAmount)]);
            // Kevin Brun N2E2 and Damien Fournier N1, at the minima of 01/05/2026 (1 828,00 and 1 824,00), at the SMIC of
            // 01/06 (1 867,02, above both), at the minima of 01/09/2026 (review 9A.R1 added May and June).
            self::assertSame(['1828.00', '1824.00', '1867.02', '1867.02', '1872.00', '1868.00'], array_map(fn (array $at): string => $this->amount($this->payslip($at[0], $at[1])->row('1000')?->employeeAmount), [['S006', '2026-05-01'], ['S009', '2026-05-01'], ['S006', '2026-08-01'], ['S009', '2026-08-01'], ['S006', '2026-09-01'], ['S009', '2026-09-01']]));
            // Hugo Marchand, apprentice of 18 to 20 years: 43 % of the SMIC of 01/06 (802,82), 51 % in his second year (952,18).
            self::assertSame(['783.90', '802.82', '952.18'], array_map(fn (string $month): string => $this->amount($this->payslip('S004', $month)->row('1000')?->employeeAmount), ['2026-05-01', '2026-06-01', '2026-09-01']));
        });
    }

    /**
     * Yanis Chabert's fixed-term contract ends on 30/09/2026, as mission M4-A plays it on the first template (step 12.3).
     * Every figure is what the independent script prints (tests/Service/Payroll/Engine/reference/revue_12_3.py): the
     * indemnity and the paid leave of the end of the contract, his six payslips, the provision of the ten who stay.
     */
    public function testTheFixedTermContractEndsInSeptember(): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            $chabert = self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($this->dossier, 'S011') ?? throw new \LogicException('S011');
            self::assertSame('2026-09-30', $chabert->getExitOn()?->format('Y-m-d'));
            $figures = fn (Payslip $payslip): array => array_map($this->amount(...), [$payslip->gross, $payslip->totals->employerContributions, $payslip->totals->netPay]);
            foreach (['2026-04' => '229.38', '2026-05' => '229.39', '2026-06' => '229.38', '2026-07' => '229.39', '2026-08' => '229.38'] as $month => $employer) {
                self::assertSame(['1950.00', $employer, '1512.90'], $figures($this->payslip('S011', $month.'-01')), $month);
            }
            $last = $this->payslip('S011', '2026-09-01');
            self::assertSame(['1170.00', '1287.00', '44.07'], [$this->amount($last->row('1500')?->employeeAmount), $this->amount($last->row('1320')?->employeeAmount), $this->amount($last->row('2655')?->employerAmount)]);
            self::assertSame(['4407.00', '2375.88', '3027.99'], $figures($last));
            foreach (['2026-10-01', '2026-11-01', '2026-12-01'] as $month) {
                self::assertNull(self::getContainer()->get(PayslipBook::class)->payslipOf($chabert, new \DateTimeImmutable($month)), $month);
            }

            // The screen's provision: the tenth of the pay since 01/06, the ten who are still there.
            $provision = self::getContainer()->get(PaidLeaveProvisions::class)->at($this->dossier, new \DateTimeImmutable('2026-12-31'));
            self::assertCount(10, $provision['lines']);
            self::assertSame('16879.99', $this->amount($provision['provision']));
        });
    }

    /** The leased forklift restated over the whole year (step 12.3): 17 500,00 / 5, and 116 days of 2024, 2025 and 2026. */
    public function testTheLeaseIsRestatedOverTheYear(): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            $analyses = self::getContainer()->get(FinancialAnalysisRepository::class)->findBy([]);
            self::assertCount(1, $analyses);
            $retreatments = $analyses[0]->getRetreatments();
            self::assertSame([350_000, 1_750_000, 812_778], [$retreatments['leaseDepreciation'], $retreatments['leaseOrigin'], $retreatments['leaseAccumulated']]);
        });
    }

    private function payslip(string $number, string $month): Payslip
    {
        $employee = self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($this->dossier, $number) ?? throw new \LogicException($number);
        $payslip = self::getContainer()->get(PayslipBook::class)->payslipOf($employee, new \DateTimeImmutable($month)) ?? throw new \LogicException($number.' '.$month);

        return PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }

    /** The balance in cents (debit positive) of the accounts under a prefix over 2026, validated entries. */
    private function movement(string $prefix, string $until): int
    {
        $sum = 0;
        $totals = self::getContainer()->get(LedgerReader::class)->accountTotals($this->dossier, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable($until), EntryScope::Validated);
        foreach (self::getContainer()->get(AccountRepository::class)->findBy([]) as $account) {
            if (str_starts_with($account->getNumber(), $prefix)) {
                $sum += ($totals[(int) $account->getId()] ?? null)?->balance()->cents ?? 0;
            }
        }

        return $sum;
    }

    /** An account's balance in cents (debit positive) up to a day, validated entries. */
    private function balance(string $number, string $until): int
    {
        $account = self::getContainer()->get(AccountRepository::class)->findOneByNumber($this->dossier, $number) ?? throw new \LogicException($number);
        $totals = self::getContainer()->get(LedgerReader::class)->accountTotals($this->dossier, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable($until), EntryScope::Validated);

        return ($totals[(int) $account->getId()] ?? null)?->balance()->cents ?? 0;
    }
}
