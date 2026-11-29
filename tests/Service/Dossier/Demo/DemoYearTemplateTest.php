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
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\DemoYearMissions;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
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
        self::assertSame(DemoInstaller::YEAR_TITLE, $this->dossier->getLibraryTitle());
        self::assertSame(TemplateLevel::Second, $this->dossier->getLibraryLevel());
        self::assertNotSame($this->dossier, self::getContainer()->get(DemoInstaller::class)->findTemplate(), 'Le premier trimestre est un autre modèle.');

        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            self::assertSame([], self::getContainer()->get(EntryRepository::class)->findDrafts(), 'Tout est validé au 31/12.');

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
            self::getContainer()->get(DemoYearMissions::class)->gestures($this->dossier, ['dotations', 'inventory', 'corporate_tax', 'validate'], $teacher, new \DateTimeImmutable('2026-11-29 08:10'));

            $reading = self::getContainer()->get(FinancialStatementsReader::class)->read($this->dossier, EntryScope::Validated);
            self::assertTrue($reading->report()->isBalanced(), 'Le bilan s’équilibre après inventaire.');
            $corporate = self::getContainer()->get(CorporateTaxReturns::class);
            // A new request reads the books again: the tax's workbench is memoised within one.
            $corporate->reset();
            $exercise = $corporate->exercise($this->dossier) ?? throw new \LogicException('2026');
            // Recalculated by the independent script: dotations 29 002,88 (I07's 2 150,00 with its sale), reprise of
            // I05's dérogatoire 592,84, the insurance prepaid 10 710,00; the result before tax 55 459,93, so XN 55 460
            // and the tax 15 % x 42 500 + 25 % x 12 960 = 9 615.
            self::assertSame(2_900_288, $this->movement('6811', '2026-12-31'));
            self::assertSame(-59_284, $this->movement('7872', '2026-12-31'));
            self::assertSame(1_071_000, $this->balance('486000', '2026-12-31'));
            $tax = $corporate->workbench($this->dossier, $exercise, false) ?? throw new \LogicException('2026');
            self::assertSame(55_460, $tax->result->value('XN'));
            self::assertSame(9_615, $tax->tax->tax);
            self::assertSame([], $tax->gaps(), 'La 2058-A reprend les livres, l’impôt passé.');
            $liasse = self::getContainer()->get(Liasses::class)->workbench($this->dossier, $exercise, true, true) ?? throw new \LogicException('The liasse is built for the PCG 2026.');
            // The liasse takes the balance up: the result of its balance sheet is its income statement's.
            self::assertSame($liasse->value('HN'), $liasse->value('DI'), 'DI = HN : le résultat 2025 est affecté.');
            self::assertSame(intdiv($reading->report()->netResult()->amount->cents + (0 <= $reading->report()->netResult()->amount->cents ? 50 : -50), 100), $liasse->value('HN'));
            foreach ($liasse->checks as $check) {
                self::assertTrue($check->holds(), $check->rule->label.' : '.$check->gap());
            }
        });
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
