<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\Period;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountOrigin;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Banking\PaymentState;
use App\Enum\Document\DocumentState;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\TemplateLevel;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\EmployeeState;
use App\Enum\Payroll\FormalityState;
use App\Enum\Payroll\SocialDueState;
use App\Enum\Payroll\WorkingTime;
use App\Enum\Shared\BtsProcess;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryLineRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\EntrySubscriptionRepository;
use App\Repository\Accounting\EntryTemplateRepository;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Analytics\BudgetRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Repository\Banking\BankRuleRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Banking\PaymentRepository;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Inventory\StockCountRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\PayrollBodyRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Lettering\LetteringBoard;
use App\Service\Accounting\Subscription\SubscriptionRun;
use App\Service\Accounting\Subscription\SubscriptionSchedule;
use App\Service\Accounting\Template\TemplateCall;
use App\Service\Analytics\AnalyticReader;
use App\Service\Analytics\Budgets\BudgetReader;
use App\Service\Assets\FixedAssetPlans;
use App\Service\Banking\Proposal\PaymentProposals;
use App\Service\Banking\Reconciliation\ReconciliationBoard;
use App\Service\Document\Preparation\AnswerKey;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Finance\Analysis\FinancialAnalysisReader;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Payroll\Declaration\SocialSchedule;
use App\Service\Payroll\Hiring\HiringFormalities;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Money;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** app:demo:install puts Menuiserie Vasseur SARL in the common library once, from fixtures/demo/: exercises, plan, journals, third parties, entries, entry templates, subscriptions. */
final class DemoInstallCommandTest extends KernelTestCase
{
    public function testInstallsTheTemplateOnceWithItsExercises(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:demo:install'));
        // The test database is usually prepared with the demonstration (tests/README.md): deleted
        // here, inside the test's transaction, so that the command installs it from nothing. Its
        // files come back after the test (DemoFilesGuard).
        $installer = self::getContainer()->get(DemoInstaller::class);
        foreach ([$installer->findTemplate(), $installer->findYearTemplate()] as $installed) {
            if (null !== $installed) {
                self::getContainer()->get(DossierEraser::class)->deleteDossier($installed);
            }
        }
        // The cases installed beside it (tests/README.md) stay.
        $cases = \count(self::getContainer()->get(DossierRepository::class)->findCommonTemplates());
        // As production syncs the millésimes before installing it: the DPAE reads the regulatory delays (step 4.2b).
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));

        self::assertSame(0, $tester->execute([]));
        // The console wraps its messages at its width.
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Menuiserie Vasseur SARL (Vasseur, à-nouveaux 2026) installé dans la bibliothèque commune', $display);
        // And the whole exercise's (review 3.9; DemoYearTemplateTest reads it).
        self::assertStringContainsString('Menuiserie Vasseur SARL (Vasseur, exercice 2026) installé dans la bibliothèque commune', $display);
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('déjà installé', $tester->getDisplay());

        $templates = self::getContainer()->get(DossierRepository::class)->findCommonTemplates();
        self::assertCount($cases + 2, $templates);
        $vasseur = self::getContainer()->get(DemoInstaller::class)->findTemplate() ?? throw new \LogicException('Installed.');
        self::assertSame(DossierKind::Template, $vasseur->getKind());
        self::assertNull($vasseur->getOwner());
        self::assertSame('2026-03-31', $vasseur->getDossierDate()->format('Y-m-d'), 'La fin du premier trimestre, dont les écritures sont saisies.');
        self::assertSame('99941273600018', $vasseur->getCompany()->getSiret());
        self::assertSame(8_000_000, $vasseur->getCompany()->getCapital()->cents);
        self::assertSame('Vasseur, à-nouveaux 2026', $vasseur->getLibraryTitle(), 'Its card in the library.');
        self::assertSame(TemplateLevel::First, $vasseur->getLibraryLevel());
        self::assertSame([BtsProcess::P1, BtsProcess::P2], $vasseur->getLibraryProcesses());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        [$exercises, $closedPeriods] = self::getContainer()->get(DossierContext::class)->within($vasseur, static fn (): array => [
            $entityManager->getRepository(Exercise::class)->findBy([], ['startsOn' => 'ASC']),
            $entityManager->getRepository(Period::class)->count(['state' => 'closed']),
        ]);
        self::assertSame(['2025', '2026'], array_map(static fn (Exercise $exercise): string => $exercise->getCode(), $exercises));
        self::assertSame([true, false], array_map(static fn (Exercise $exercise): bool => $exercise->isClosed(), $exercises));
        self::assertSame(12, $closedPeriods);

        // Its plan: the PCG 2026 (the exercise it starts in opens in 2026) and its own accounts, its six journals.
        self::assertSame('pcg-2026', $vasseur->getChartCode());
        [$accounts, $journals] = self::getContainer()->get(DossierContext::class)->within($vasseur, static fn (): array => [
            $entityManager->getRepository(Account::class)->findBy([], ['number' => 'ASC']),
            $entityManager->getRepository(Journal::class)->findBy([], ['code' => 'ASC']),
        ]);
        $account = static function (string $number) use ($accounts): ?Account {
            foreach ($accounts as $account) {
                if ($account->getNumber() === $number) {
                    return $account;
                }
            }

            return null;
        };
        $bank = $account('512100');
        self::assertNotNull($bank);
        self::assertSame('Crédit Coopératif', $bank->getLabel());
        self::assertSame(AccountOrigin::Reference, $bank->getOrigin(), 'Le compte du plan garde son origine sous son nouvel intitulé.');
        self::assertSame(AccountOrigin::Created, $account('606110')?->getOrigin());
        self::assertSame('Emprunt Banque Populaire 2023 (fourgon, plaqueuse)', $account('164100')?->getLabel());
        self::assertTrue($account('401000')?->isCollective());
        self::assertSame(
            ['ACH Achats', 'AN À-nouveaux', 'BQ1 Crédit Coopératif 512100', 'BQ2 Banque Populaire 512200', 'CAI Caisse 530000', 'OD Opérations diverses', 'VTE Ventes'],
            array_map(static fn (Journal $j): string => trim($j->getCode().' '.$j->getLabel().' '.$j->getCounterpartAccount()?->getNumber()), $journals),
        );

        // Its 59 third parties (donnees/demo/tiers.yaml): customers and suppliers on their collectives.
        $thirdParties = self::getContainer()->get(DossierContext::class)->within($vasseur, static fn (): array => $entityManager->getRepository(ThirdParty::class)->findBy([], ['code' => 'ASC']));
        self::assertCount(59, $thirdParties);
        $byKind = array_count_values(array_map(static fn (ThirdParty $t): string => $t->getKind()->value, $thirdParties));
        self::assertSame(['other' => 12, 'customer' => 26, 'supplier' => 21], $byKind, 'Codes A, C, D, E, F, O dans l’ordre.');
        $byCode = [];
        foreach ($thirdParties as $thirdParty) {
            $byCode[$thirdParty->getCode()] = $thirdParty;
        }
        $scierie = $byCode['F0001'];
        self::assertSame(['Scierie du Haut-Forez', '401000', '401SCIE', '512904337', 'FR41512904337', '30 jours date de facture'], [$scierie->getName(), $scierie->getAccount()?->getNumber(), $scierie->getAuxiliaryCode(), $scierie->getSiren(), $scierie->getVatNumber(), $scierie->getPaymentTerms()->label()]);
        self::assertSame(['404000', '404MBIN'], [$byCode['F0019']->getAccount()?->getNumber(), $byCode['F0019']->getAuxiliaryCode()]);
        self::assertSame('Fin de mois + 45 jours', $byCode['C0017']->getPaymentTerms()->label());
        self::assertSame([null, null, PaymentMethod::Card], [$byCode['F0021']->getAccount(), $byCode['F0021']->getAuxiliaryCode(), $byCode['F0021']->getPaymentMethod()], 'Station U : aucun compte, le ticket se saisit en banque.');
        self::assertSame(['431000', null, ThirdPartyKind::Other], [$byCode['O0001']->getAccount()?->getNumber(), $byCode['O0001']->getAuxiliaryCode(), $byCode['O0001']->getKind()]);
        self::assertSame('164100', $byCode['E0001']->getAccount()?->getNumber());
        self::assertTrue($byCode['C0019']->isIndividual());
        self::assertSame(['DE', 'DE999999999'], [$byCode['F0006']->getCountry(), $byCode['F0006']->getVatNumber()]);

        // Its opening balance: one validated entry of AN, balanced at 459 260,31 (ouverture-2026.yaml).
        $context = self::getContainer()->get(DossierContext::class);
        // The install clears the entity manager as it goes: what follows reads lazily, inside the dossier.
        $context->enter($vasseur);
        $entries = $context->within($vasseur, static fn (): array => self::getContainer()->get(EntryRepository::class)->findBy([], ['id' => 'ASC']));
        self::assertCount(250, $entries, 'La reprise de 2025, les à-nouveaux, les écritures du trimestre (sans la paie), les deux abonnements de mars, les 16 écritures que la paie passe par la passerelle et les deux règlements de fin mars (day_to_day.yaml).');
        // The exercise 2025 in the books (review 5.8): one validated entry, the closing balance and the summarised
        // income statement (ouverture-2026.yaml), its result the opening's 120000; then closed with its months.
        $reprise = array_values(array_filter($entries, static fn ($entry): bool => 'REPRISE-2025' === $entry->getDocument()))[0];
        self::assertSame(['OD-2025-00001', '2025-12-31', true], [$reprise->getNumberLabel(), $reprise->getEntryDate()->format('Y-m-d'), $reprise->getExercise()->isClosed()]);
        $result = 0;
        foreach ($reprise->getLines() as $line) {
            if (\in_array($line->getAccount()->getNumber()[0], ['6', '7'], true)) {
                $result += $line->getCredit()->cents - $line->getDebit()->cents;
            }
        }
        self::assertSame(3_642_500, $result, 'Résultat 2025 : 36 425,00, le 120000 des à-nouveaux.');
        // A closed exercise's lines are history: the lettering reads the customers' open items once, on the opening.
        $customers = self::getContainer()->get(AccountRepository::class)->findOneBy(['number' => '411000']) ?? throw new \LogicException('411000');
        $lettering = self::getContainer()->get(EntryLineRepository::class)->findOnAccount($customers, null, true);
        self::assertSame([], array_filter($lettering, static fn ($line): bool => 'REPRISE-2025' === $line->getEntry()->getDocument()));
        self::assertNotSame([], array_filter($lettering, static fn ($line): bool => 'AN-2026-001' === $line->getEntry()->getDocument()));
        $opening = array_values(array_filter($entries, static fn ($entry): bool => 'AN-2026-001' === $entry->getDocument()))[0];
        self::assertSame(['AN-2026-00001', 'AN-2026-001', '2026-01-01', EntryOrigin::Opening, 67], [$opening->getNumberLabel(), $opening->getDocument(), $opening->getEntryDate()->format('Y-m-d'), $opening->getOrigin(), \count($opening->getLines())]);
        self::assertSame([45_926_031, 45_926_031], [$opening->totalDebit()->cents, $opening->totalCredit()->cents]);

        // Its balances, read at the 01/01/2026 against the prepared data's controls.
        $reader = self::getContainer()->get(LedgerReader::class);
        $day = new \DateTimeImmutable('2026-01-01');
        $balance = static fn (string $number): int => $reader->accountBalance($account($number) ?? throw new \LogicException($number), $day, $day, EntryScope::Validated)->balance()->cents;
        $owed = static fn (string $code): int => $reader->thirdPartyBalance($byCode[$code], $day, $day, EntryScope::Validated)->balance()->cents;
        $context->within($vasseur, static function () use ($balance, $owed): void {
            self::assertSame(821_645, $balance('512100'), 'Crédit Coopératif, relevé n° 12.');
            self::assertSame(10_531_800, $balance('411000'), 'Clients : 105 318,00, les 13 factures ouvertes.');
            self::assertSame(-2_719_644 - 384_000, $balance('401000'), 'Fournisseurs : 27 196,44, les 10 factures ouvertes, plus le loyer de janvier (3 840,00) saisi le 01/01.');
            self::assertSame(684_000, $owed('C0031'), 'Bâti-Confort : 6 840,00 en 416000.');
            self::assertSame(-286_200, $owed('C0019'), 'Girard : l’acompte de 2 862,00 reçu en 419100.');
            self::assertSame(-1_500_000, $owed('A0001'), 'Compte courant de Bernard Vasseur, 455100.');
        });

        // The quarter: validated by date, but for the last entries of March and the two drafts the
        // subscriptions generate; February's VAT liquidated, March's left to do.
        $states = [];
        foreach ($entries as $entry) {
            $key = $entry->getJournal()->getCode().' '.($entry->isValidated() ? 'validée' : 'brouillard');
            $states[$key] = ($states[$key] ?? 0) + 1;
        }
        ksort($states);
        self::assertSame([
            'ACH brouillard' => 4, 'ACH validée' => 47, 'AN validée' => 1, 'BQ1 brouillard' => 1, 'BQ1 validée' => 31, 'BQ2 brouillard' => 2, 'BQ2 validée' => 104, 'CAI brouillard' => 1,
            'CAI validée' => 1, 'OD validée' => 11, 'VTE brouillard' => 2, 'VTE validée' => 45,
        ], $states, 'États par journal.');
        $drafts = array_map(static fn ($entry): string => $entry->getDocument(), array_values(array_filter($entries, static fn ($entry): bool => !$entry->isValidated())));
        sort($drafts);
        self::assertSame(['4471203', 'BFM-26-0412', 'ECH-EMP1-33', 'ESP-0331', 'FRAIS-BQ2-03', 'FV-2026-0045', 'FV-2026-0046', 'LBE-2026-03', 'LOY-2026-03', 'PRL-26-00702'], $drafts);
        $purchase = array_values(array_filter($entries, static fn ($entry): bool => 'FA-2601-0012' === $entry->getDocument()))[0];
        self::assertSame(['601000', '624100', '445660', '401000'], array_map(static fn ($line): string => $line->getAccount()->getNumber(), $purchase->getLines()));
        self::assertSame([415_812, '2026-02-07'], [$purchase->totalCredit()->cents, $purchase->getLines()[3]->getDueDate()?->format('Y-m-d')]);
        $context->within($vasseur, static function () use ($reader, $account): void {
            $at = static fn (string $number, string $day): int => $reader->accountBalance($account($number) ?? throw new \LogicException($number), new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable($day), EntryScope::Validated)->balance()->cents;
            // operations-2026.md § 2.5: January's balances, the payroll's from the engine (review 4.7a): the
            // prepared data's 512200 15 116,78, 431000 8 748,56, 437100 1 838,78 and 442100 883,70 move by
            // the employer's provident share left out of Paul Vasseur's net taxable (DECISIONS 4.3c: 60,08 ×
            // 9,9 % = 5,95 of withholding tax less) and the rounding rubrique by rubrique (DECISIONS 4.3b:
            // 0,05 on the Urssaf, 0,03 on the pension, 0,02 on the net). Under IDCC 3222 from 01/01/2026 (step 9A.13),
            // Claire Bonnet's complement of conventional seniority bonus (1015, 20,87: 255,87 at 15 years for a TAM-N5E3,
            // art. 20, annexe 1 of the agreement of 29 January 2025, against her 235,00 of 1010) moves 512200 by her net
            // (15,84 more paid), 431000 by 16,15, 437100 by 2,98 and 442100 by 0,70 (4,1 % of 17,10 of net taxable).
            self::assertSame(
                [3_109_029, 1_509_501, 11_272_990, 684_000, -1_414_080, -876_476, -184_179, -87_845, -888_379, 0, 0, 0],
                array_map(static fn (string $number): int => $at($number, '2026-01-31'), ['512100', '512200', '411000', '416000', '401000', '431000', '437100', '442100', '445510', '445710', '445660', '421000']),
                'Soldes au 31/01/2026 (operations-2026.md § 2.5).',
            );
            $revenue = 0;
            foreach (['701000', '704000', '708500', '708800', '709100'] as $number) {
                $revenue -= $at($number, '2026-01-31');
            }
            self::assertSame(7_840_592, $revenue, 'Chiffre d’affaires de janvier : 78 405,92 HT.');
            // § 4: the Crédit Coopératif at the end of February and of March.
            self::assertSame([1_388_389, 2_760_029], [$at('512100', '2026-02-28'), $at('512100', '2026-03-31')], 'Crédit Coopératif : 13 883,89 puis 27 600,29.');
            // The machining centre's deposit (05/02) is imputed on its invoice of 16/03: 103 800,00 - 25 200,00 left to pay on 15/04.
            self::assertSame([2_520_000, 0, -7_860_000], [$at('409100', '2026-02-28'), $at('409100', '2026-03-31'), $at('404000', '2026-03-31')]);
        });

        // Its entry templates (step 1.4b): the rent, the leasing, the fees, a purchase and a sale at 20 %, the bank's;
        // then the standard ones (step 3.3): constitution, capital, allocation of the result.
        $templates = $context->within($vasseur, static fn (): array => self::getContainer()->get(EntryTemplateRepository::class)->findByDossier($vasseur));
        self::assertSame(['ACHAT20 ACH', 'AFFPERTE OD', 'AFFRES OD', 'CAPAUGN OD', 'CAPFRAIS ACH', 'CAPINCR OD', 'CAPLIBN BQ1', 'CAPNAT OD', 'CAPSOUS OD', 'CAPVERS OD', 'CBAIL ACH', 'FRAISBQ2 BQ2', 'HONOR ACH', 'LOYER ACH', 'REGLFOUR BQ2', 'VENTE20 VTE'], array_map(static fn ($t): string => $t->getCode().' '.$t->getJournal()->getCode(), $templates));
        $rent = $templates[13];
        $call = $context->within($vasseur, static fn (): array => TemplateCall::lines($rent, new \DateTimeImmutable('2026-02-01'), Money::cents(320_000), '', '', $account));
        self::assertSame(
            [['613200', 320_000, 0], ['445660', 64_000, 0], ['401SCIV', 0, 384_000]],
            array_map(static fn ($line): array => [$line->account, $line->debit, $line->credit], $call['lines']),
            'Le loyer de février : 3 200,00 HT, 640,00 de TVA, 3 840,00 à la SCI (LOY-2026-02).',
        );

        // Its fixed assets (step 3.4): the twelve of the opening, whose gross values and depreciation at
        // 31/12/2025 are the opening balance's (immobilisations.yaml: 225 200,00 and 117 034,42, account by
        // account), and the machining centre by components (2026: 5 587,50 + 1 800,00 = 7 387,50); the
        // planer's dérogatoire is taken back in 2026 (592,84); the van I07, sold on 30/06/2026, is depreciated
        // up to that day (21 500,00 × 180 / 1 800 = 2 150,00), the dust extractor I14 from 20/11/2026
        // (6 000,00 × 41 / 2 880 = 85,42).
        $context->within($vasseur, static function () use ($vasseur, $reader, $account): void {
            $assets = self::getContainer()->get(FixedAssetRepository::class)->findByDossier($vasseur);
            $plans = self::getContainer()->get(FixedAssetPlans::class);
            $gross = [];
            $depreciation = [];
            $dotations = [];
            foreach ($assets as $asset) {
                $plan = $plans->plan($vasseur, $asset);
                if (!\in_array($asset->getCode(), ['I13', 'I14'], true)) {
                    $gross[$asset->getAccount()->getNumber()] = ($gross[$asset->getAccount()->getNumber()] ?? 0) + $asset->getCost()->cents;
                    if (null !== $asset->getDepreciationAccount()) {
                        $number = $asset->getDepreciationAccount()->getNumber();
                        $depreciation[$number] = ($depreciation[$number] ?? 0) - $plan->cumulativeAt(new \DateTimeImmutable('2025-12-31'))->cents;
                    }
                }
                $dotations[$asset->getCode()] = $plan->rowAt(new \DateTimeImmutable('2026-12-31'))?->dotation->cents;
            }
            self::assertSame(22_520_000, array_sum($gross));
            self::assertSame(-11_703_442, array_sum($depreciation));
            foreach ($gross + $depreciation as $number => $balance) {
                $books = $reader->accountBalance($account((string) $number) ?? throw new \LogicException((string) $number), new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-01'), EntryScope::Validated)->balance()->cents;
                self::assertSame($books, $balance, 'Le compte '.$number.' des fiches est celui de la balance d’ouverture.');
            }
            ksort($dotations);
            self::assertSame(['I01' => null, 'I02' => 37_777, 'I03' => 420_000, 'I04' => 57_812, 'I05' => 174_978, 'I06' => 371_429, 'I07' => 215_000, 'I08' => 680_000, 'I09' => 140_000, 'I10' => 56_000, 'I11' => null, 'I12' => null, 'I13' => 738_750, 'I14' => 8_542], $dotations);
            $planer = array_values(array_filter($assets, static fn ($asset): bool => 'I05' === $asset->getCode()))[0];
            self::assertSame(-59_284, $plans->plan($vasseur, $planer)->rowAt(new \DateTimeImmutable('2026-12-31'))?->derogatory?->cents);
        });

        // Its subscriptions (step 1.4c): the rent and the leasing from March, into the brouillard;
        // March's are generated at install (the dossier's date is 31/03), April's come next.
        $subscriptions = $context->within($vasseur, static fn (): array => self::getContainer()->get(EntrySubscriptionRepository::class)->findByDossier($vasseur));
        self::assertSame(
            ['Crédit-bail du chariot élévateur CBAIL 41200 5 2026-03 30 1 draft', 'Loyer de l\'atelier LOYER 320000 1 2026-03 10 1 draft'],
            array_map(static fn ($s): string => implode(' ', [$s->getLabel(), $s->getTemplate()->getCode(), $s->getAmount()?->cents, $s->getDayOfMonth(), $s->getFirstMonth()->format('Y-m'), $s->getOccurrences(), $s->getGenerated(), $s->getTarget()->value]), $subscriptions),
        );
        self::assertSame('2026-04-01', SubscriptionSchedule::next($subscriptions[1]->getFirstMonth(), 1, 10, 1)?->format('Y-m-d'));

        // A lettering under way (letterings.yaml), by amount: the Scierie's two December invoices and
        // January's and February's with their transfers (A 7 878,00, B 4 704,00, C 4 158,12, D
        // 6 394,80, E 5 691,60), SCI Vasseur's rent and Loire Bail's lease of January and February;
        // the Scierie's three March invoices are left open, and March's direct debits of the rent and
        // the lease (their invoices are drafts), and the other suppliers.
        $context->within($vasseur, static function (): void {
            $board = self::getContainer()->get(LetteringBoard::class);
            $lettered = [];
            foreach (self::getContainer()->get(EntryLineRepository::class)->findBy(['letter' => ['A', 'B', 'C', 'D', 'E']]) as $line) {
                $party = $line->getThirdParty();
                if (null === $party || !\in_array($party->getCode(), ['F0001', 'F0009', 'F0018'], true)) {
                    continue;
                }
                $lettered[] = $party->getCode().' '.$line->getLetter().' '.($line->getDebit()->cents ?: -$line->getCredit()->cents).' '.$line->getLetteredOn()?->format('Y-m-d');
            }
            sort($lettered);
            self::assertSame([
                'F0001 A -787800 2026-03-31', 'F0001 A 787800 2026-03-31', 'F0001 B -470400 2026-03-31', 'F0001 B 470400 2026-03-31',
                'F0001 C -415812 2026-03-31', 'F0001 C 415812 2026-03-31', 'F0001 D -639480 2026-03-31', 'F0001 D 639480 2026-03-31',
                'F0001 E -569160 2026-03-31', 'F0001 E 569160 2026-03-31',
                'F0009 A -384000 2026-03-31', 'F0009 A 384000 2026-03-31', 'F0009 B -384000 2026-03-31', 'F0009 B 384000 2026-03-31',
                'F0018 A -49440 2026-03-31', 'F0018 A 49440 2026-03-31', 'F0018 B -49440 2026-03-31', 'F0018 B 49440 2026-03-31',
            ], $lettered);
            $open = [];
            foreach ($board->rows() as $row) {
                if (\in_array($row->key->code(), ['401SCIE', '401SCIV', '401LBAI'], true)) {
                    $open[$row->key->code()] = [$row->openLines, $row->openBalance()->cents];
                }
            }
            ksort($open);
            // March: Scierie 8 104,80 + 5 398,80 + 6 345,60; the direct debits of the rent and the lease.
            self::assertSame(['401LBAI' => [1, 49_440], '401SCIE' => [3, -1_984_920], '401SCIV' => [1, 384_000]], $open);
        });

        // Up to 30/04, April of both: two drafts, LOY-2026-04 = 3 840,00, LBE-2026-04 = 494,40.
        $outcome = $context->within($vasseur, static fn () => self::getContainer()->get(SubscriptionRun::class)->generate($vasseur, new \DateTimeImmutable('2026-04-30'), 'test', new \DateTimeImmutable('2026-11-28 10:00')));
        self::assertSame([2, 0, []], [$outcome->drafts, $outcome->pending, $outcome->faults]);
        $context->within($vasseur, static function () use ($vasseur): void {
            $entries = self::getContainer()->get(EntryRepository::class);
            self::assertSame(384_000, $entries->findOneBy(['dossier' => $vasseur, 'document' => 'LOY-2026-04'])?->totalDebit()->cents);
            self::assertSame(49_440, $entries->findOneBy(['dossier' => $vasseur, 'document' => 'LBE-2026-04'])?->totalDebit()->cents);
            self::assertSame('2026-04-05', $entries->findOneBy(['dossier' => $vasseur, 'document' => 'LBE-2026-04'])?->getEntryDate()->format('Y-m-d'));
        });

        // Its stock (step 2.5, stock.yaml): the stock at 31/12/2025 of the prepared data, 41 352,18 + 4 953,10 + 7 847,80
        // = 54 153,08; at 31/03, + the receipt BR-2026-0029 (18,40 m² × 63,50 = 1 168,40 and 4,80 × 98,00 = 470,40) + the
        // production of PF001 (2 × 768,00) − MP016 (the lot of 2,40 at 115,00 = 276,00) − MC003 (1 roll at 36,00) − MP014
        // (14,30 for 869,44 + 5,70 × 62,00 = 1 222,84) = 55 793,04. MP016 falls below its minimum (4 < 5), as MP027 already is.
        $context->within($vasseur, static function () use ($vasseur): void {
            $reader = self::getContainer()->get(StockReader::class);
            $value = static fn (array $lines): int => array_sum(array_map(static fn ($line): int => $line->position->value->cents, $lines));
            self::assertSame(5_415_308, $value($reader->state($vasseur, new \DateTimeImmutable('2026-01-01'))));
            $march = $reader->state($vasseur, new \DateTimeImmutable('2026-03-31'));
            self::assertSame(5_579_304, $value($march));
            $byCode = [];
            foreach ($march as $line) {
                $byCode[$line->article->getCode()] = [(string) $line->position->quantity->strippedOfTrailingZeros(), $line->position->value->cents, $line->isBelowMinimum()];
            }
            self::assertSame(['36.9', 231_540, false], $byCode['MP014']);
            self::assertSame(['4', 47_200, true], $byCode['MP016']);
            self::assertSame(['4', 304_080, false], $byCode['PF001'], '(1 504,80 + 1 536,00) / 4 = 760,20.');
            self::assertSame(['MP016', 'MP027'], array_keys(array_filter($byCode, static fn (array $row): bool => $row[2])), 'MP027 opens the year below its minimum: 22 m for 50.');
        });

        // Its payroll settings (step 4.1, payroll.yaml): the establishment, four fictitious bodies,
        // the standard plan paid to them and its own health insurance, 28,00 € on each side.
        $context->within($vasseur, static function () use ($vasseur): void {
            $establishment = self::getContainer()->get(PayrollEstablishmentRepository::class)->findOfDossier($vasseur);
            self::assertSame(['8.69', '2.1', null, '151.67'], [$establishment?->getHeadcount(), $establishment?->getWorkAccidentRate(), $establishment?->getMobilityRate(), $establishment?->getMonthlyHours()]);
            $bodies = self::getContainer()->get(PayrollBodyRepository::class)->findByDossier($vasseur);
            self::assertSame(['Urssaf Rhône-Alpes (simulée)', 'Caisse de retraite Loire-Forez (fictive)', 'Prévoyance Forez Mutuelle (fictive)', 'Mutuelle des Monts du Forez (fictive)'], array_map(static fn ($body): string => $body->getName(), $bodies));
            $items = self::getContainer()->get(PayrollItemRepository::class);
            // 66 rubriques of the standard plan, its own health insurance (2010), plus the five of IDCC 3222 (step 9A.13: 1015, 1150, 1221, 1226, 1350).
            self::assertCount(72, $items->findPlan($vasseur));
            self::assertSame('Urssaf Rhône-Alpes (simulée)', $items->findOneByCode($vasseur, '2200')?->getBody()?->getName());
            $health = $items->findOneByCode($vasseur, '2010');
            self::assertSame([2800, 2800, 'Mutuelle des Monts du Forez (fictive)'], [$health?->getEmployeeRate()->getAmount()?->cents, $health?->getEmployerRate()->getAmount()?->cents, $health?->getBody()?->getName()]);
        });

        // Its employees (step 4.2a, employees.yaml): S001 to S011, Yanis Chabert's CDD to come on
        // 01/04; Hugo Marchand's apprenticeship at 27 % then 43 % of the minimum wage, Julien Roche's
        // raise from 01/04, Sandrine Gauthier's part time.
        $context->within($vasseur, static function () use ($vasseur): void {
            $employees = self::getContainer()->get(EmployeeRepository::class)->findByDossier($vasseur);
            self::assertSame(['S001', 'S002', 'S003', 'S004', 'S005', 'S006', 'S007', 'S008', 'S009', 'S010', 'S011'], array_map(static fn ($e): string => $e->getRegistrationNumber(), $employees));
            $today = $vasseur->getDossierDate();
            self::assertCount(10, array_filter($employees, static fn ($e): bool => EmployeeState::Present === $e->stateAt($today)));
            [$paul, , $thomas, $hugo, $julien, , $sandrine, , , , $yanis] = $employees;
            self::assertTrue($paul->termsAt($today)->isExecutive());
            self::assertSame([240_000, '151.67'], [$thomas->termsAt($today)->getBaseSalary()->cents, $thomas->termsAt($today)->getMonthlyHours()]);
            self::assertSame([48_649, 49_222, 78_390], array_map(static fn ($t): int => $t->getBaseSalary()->cents, $hugo->getTerms()));
            self::assertSame(ContractType::Apprenticeship, $hugo->getContractType());
            self::assertNull($hugo->getWithholdingRate());
            self::assertSame([225_000, 238_000], [$julien->termsAt($today)->getBaseSalary()->cents, $julien->termsAt(new \DateTimeImmutable('2026-04-01'))->getBaseSalary()->cents]);
            self::assertSame([WorkingTime::PartTime, '104', 147_680], [$sandrine->termsAt($today)->getWorkingTime(), $sandrine->termsAt($today)->getMonthlyHours(), $sandrine->termsAt($today)->getBaseSalary()->cents]);
            self::assertSame([ContractType::FixedTerm, '2026-09-30', EmployeeState::Upcoming], [$yanis->getContractType(), $yanis->getContractEndsOn()?->format('Y-m-d'), $yanis->stateAt($today)]);

            // His formalities (step 4.2b, hiring.yaml): the DPAE of 30/03 and the Urssaf affiliation
            // with it; the visit and the three other affiliations left to do. The older hires are
            // before the dossier.
            $formalities = self::getContainer()->get(HiringFormalities::class);
            self::assertSame(['DPAE-2026-000001', '2026-03-30', false], [$formalities->declaration($yanis)?->getNumber(), $formalities->declaration($yanis)?->getDeclaredOn()->format('Y-m-d'), $formalities->declaration($yanis)?->isLate()]);
            $list = $formalities->checklist($yanis, $today);
            self::assertSame([FormalityState::Done, FormalityState::ToDo, '2026-07-01', 3], [$list->dpae, $list->visit, $list->visitDeadline->format('Y-m-d'), $list->affiliationsMissing]);
            self::assertFalse($formalities->checklist($paul, $today)->followed);
        });

        // Its payroll (review 4.7a, payslips.yaml): December 2025 to March 2026 validated and closed, ten
        // payslips a month (Yanis Chabert comes in April), April the month paid; each month of 2026 posted
        // by the payroll (PAIE-2026-01…) and paid through the gateway - March's contributions fall due on
        // 15/04, after the dossier's date. December's, owed in the opening balance, were paid on 15/01.
        $context->within($vasseur, static function () use ($vasseur): void {
            $book = self::getContainer()->get(PayslipBook::class);
            self::assertSame('2026-04-01', $book->month($vasseur)->format('Y-m-d'));
            foreach (['2025-12-01', '2026-01-01', '2026-02-01', '2026-03-01'] as $month) {
                $payslips = $book->payslipsOf($vasseur, new \DateTimeImmutable($month));
                self::assertCount(10, $payslips, $month);
                self::assertCount(10, array_filter($payslips, static fn ($payslip): bool => $payslip->isValidated()), $month);
            }
            $entries = self::getContainer()->get(EntryRepository::class);
            $paie = $entries->findOneBy(['dossier' => $vasseur, 'document' => 'PAIE-2026-01']);
            self::assertSame(['OD', '2026-01-31', 'payroll', true], [$paie?->getJournal()->getCode(), $paie?->getEntryDate()->format('Y-m-d'), $paie?->getSource(), $paie?->isValidated()]);
            $states = [];
            foreach (self::getContainer()->get(SocialSchedule::class)->of($vasseur) as $due) {
                $states[$due->document] = $due->state;
            }
            self::assertSame(SocialDueState::Paid, $states['COT-URSSAF-2025-12']);
            self::assertSame(SocialDueState::Paid, $states['PAS-2026-02']);
            self::assertSame(SocialDueState::Due, $states['COT-URSSAF-2026-03']);
            self::assertCount(20, $states, 'Four bodies and the withholding tax, four months.');
            self::assertSame(['VIRSAL-2026-03', '2026-03-31'], [$entries->findOneBy(['dossier' => $vasseur, 'document' => 'VIRSAL-2026-03'])?->getDocument(), $entries->findOneBy(['dossier' => $vasseur, 'document' => 'VIRSAL-2026-03'])?->getEntryDate()->format('Y-m-d')]);
        });

        // Its bank (step 2.6a, bank.yaml): three rules; the Crédit Coopératif's statements of January
        // (8 216,45 to 31 090,29, operations-2026.md § 4) and February (to 13 883,89) reconciled; March's
        // left to reconcile: the 27 600,29 of the books less the cheque CHQ-7702164 of 2 395,20 not
        // debited, plus a commission of 8,00 the books do not hold - 29 987,49 at the bank.
        $context->within($vasseur, static function () use ($vasseur): void {
            self::assertCount(3, self::getContainer()->get(BankRuleRepository::class)->findInOrder($vasseur));
            $statements = array_reverse(self::getContainer()->get(BankStatementRepository::class)->findLatestFirst($vasseur));
            self::assertSame([[1, 821_645, 3_109_029, true], [2, 3_109_029, 1_388_389, true], [3, 1_388_389, 2_998_749, false]], array_map(static fn ($s): array => [$s->getNumber(), $s->getOpeningBalance()->cents, $s->getClosingBalance()->cents, $s->isReconciled()], $statements));
            // Nothing of March is pointed yet: its eight movements carried by the bank are proposed at G,
            // the commission is left to post and the cheque outstanding once they are pointed.
            $view = self::getContainer()->get(ReconciliationBoard::class)->view($statements[2], Assistance::at(AssistanceLevel::Guided));
            self::assertCount(8, $view->proposals);
            self::assertSame([2_760_029, 9, 9], [$view->report->accountBalance->cents, \count($view->report->toPost), \count($view->report->outstanding)]);
            self::assertTrue($view->report->gap()->isZero());
        });

        // Review 2.12a. The pièces of January (documents.yaml): printed by the generator, each arrived
        // on its date and posted to its entry; FA-2601-0012 reads 3 465,10 + 693,02 = 4 158,12.
        $context->within($vasseur, static function () use ($vasseur): void {
            $all = self::getContainer()->get(DocumentRepository::class)->findByDossier($vasseur);
            $pieces = array_values(array_filter($all, static fn ($piece): bool => $piece->getReceivedOn() < new \DateTimeImmutable('2026-04-01')));
            self::assertCount(14, $pieces);
            // Review 2.12b: the pièces of April the mission of lot 2 is played on (mission.yaml), left to
            // process, each with what the teacher slipped in: Faure's entry on 607000, the Miroiterie's
            // rate read at 10 % (12,60 × 63,50 = 800,10 HT, 160,02 of VAT at 20 %, 960,12), Forez
            // Télécom arriving twice.
            $april = array_values(array_filter($all, static fn ($piece): bool => $piece->getReceivedOn() >= new \DateTimeImmutable('2026-04-01')));
            self::assertCount(6, $april);
            foreach ($april as $piece) {
                self::assertSame(DocumentState::ToProcess, $piece->getState(), (string) $piece->getNumber());
            }
            $byNumber = [];
            foreach ($april as $piece) {
                $byNumber[(string) $piece->getNumber()][] = $piece;
            }
            self::assertCount(2, $byNumber['FT-2604-31022']);
            self::assertCount(1, array_filter($byNumber['FT-2604-31022'], static fn ($piece): bool => null !== $piece->getDuplicateOf()));
            $miroiterie = $byNumber['FM-2026-0158'][0];
            self::assertSame(['10', 80_010, 16_002, 96_012], [$miroiterie->getVatLines()[0]->rate, $miroiterie->getTotalExcludingTax()?->cents, $miroiterie->getTotalVat()?->cents, $miroiterie->getTotalIncludingTax()?->cents]);
            self::assertSame('20', AnswerKey::fromArray($miroiterie->getAnswerKey() ?? [])->reading->vatLines[0]->rate);
            self::assertSame('607000', PieceProposal::fromArray($byNumber['F26-0118'][0]->getProposal() ?? [])->lines[0]->account);
            foreach ($pieces as $piece) {
                self::assertSame(DocumentState::Posted, $piece->getState(), (string) $piece->getNumber());
                self::assertSame($piece->getNumber(), $piece->getEntry()?->getDocument());
                self::assertNotNull($piece->getGeneration(), 'Printed by the generator.');
            }
            $scierie = array_values(array_filter($pieces, static fn ($piece): bool => 'FA-2601-0012' === $piece->getNumber()))[0];
            self::assertSame(['2026-01-08', 346_510, 69_302, 415_812, 'CF-2026-0001'], [$scierie->getReceivedOn()->format('Y-m-d'), $scierie->getTotalExcludingTax()?->cents, $scierie->getTotalVat()?->cents, $scierie->getTotalIncludingTax()?->cents, $scierie->getOrderReference()]);
            self::assertStringStartsWith('%PDF', self::getContainer()->get(DossierFiles::class)->read((int) $vasseur->getId(), $scierie->getFileKey()));

            // The day-to-day of the end of March (day_to_day.yaml): a cheque to remit, a supplier paid
            // from the till, an inventory counted in part.
            $payments = self::getContainer()->get(PaymentRepository::class)->findBy([], ['id' => 'ASC']);
            self::assertSame([['4471203', PaymentState::ToDeposit, 846_960], ['ESP-0331', PaymentState::Recorded, 22_368]], array_map(static fn ($payment): array => [$payment->getReference(), $payment->state(), $payment->getAmount()->cents], $payments));
            $counts = self::getContainer()->get(StockCountRepository::class)->findBy([]);
            self::assertCount(1, $counts);
            self::assertTrue($counts[0]->isDraft());
            self::assertCount(3, array_filter($counts[0]->getLines(), static fn ($line): bool => null !== $line->counted));

            // Lettered: every supplier the quarter paid invoice by invoice, so the payment proposal
            // signals three payments only (17 before): March's direct debits of the rent and the lease,
            // whose invoices are still drafts, and the deposit paid for the machining centre (409100).
            $unmatched = [];
            foreach (self::getContainer()->get(PaymentProposals::class)->unmatched($vasseur) as $id => $amount) {
                $unmatched[(string) self::getContainer()->get(EntityManagerInterface::class)->find(ThirdParty::class, $id)?->getCode()] = $amount->cents;
            }
            ksort($unmatched);
            self::assertSame(['F0009' => 384_000, 'F0018' => 49_440, 'F0019' => 2_520_000], $unmatched);

            // Review 5.8: the till is funded on 02/03 (300,00 from the Banque Populaire) before it pays 223,68 on
            // 31/03; the sales carry their family - the staircases of the quarter, validated: PF009 7 950,00 and
            // four PF010 at 4 200,00 = 24 750,00.
            $till = self::getContainer()->get(AccountRepository::class)->findOneBy(['number' => '530000']) ?? throw new \LogicException('530000');
            $till = self::getContainer()->get(LedgerReader::class)->accountBalance($till, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31'), EntryScope::WithDrafts)->balance()->cents;
            self::assertSame(30_000 - 22_368, $till);
            $families = self::getContainer()->get(AnalyticAxisRepository::class)->findOneBy(['code' => 'FAMILLES']) ?? throw new \LogicException('FAMILLES');
            $sold = [];
            foreach (self::getContainer()->get(AnalyticReader::class)->balance($families, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31'), EntryScope::Validated) as $section) {
                $sold[$section->section->getCode()] = $section->total()->products->cents;
            }
            self::assertSame(2_475_000, $sold['ESCALIERS'] ?? null);
            self::assertSame(['AGENCEMENT', 'ESCALIERS', 'FENETRES', 'PORTES', 'VOLETS'], array_keys($sold));

            // The budget 2026's steps 5.3b: January sells 8 × 1 380,00 + 1 × 7 950,00 = 18 990,00,
            // collecting 3 798,00 of VAT; the forecast balance sheet balances; over the quarter PF001
            // sold 49 for 65 693,52, as the books have it (− 1 926,48 against 1 380,00), and PF009 1 for 7 950,00.
            $budget = self::getContainer()->get(BudgetRepository::class)->findOneBy(['label' => 'Budget 2026']) ?? throw new \LogicException('Installed.');
            $calculation = self::getContainer()->get(BudgetReader::class)->calculate($budget);
            self::assertSame(379_800, $calculation['cash']?->vat['collected'][0]->cents);
            self::assertTrue($calculation['statements']?->balanced());
            self::assertSame(-192_648, $calculation['sales']?->turnover['unit']->cents);
            self::assertCount(2, $calculation['costs']->rows ?? []);

            // The financial analysis (5.4a): the lease's payments proposed from 612 (3 × 412,00 = 1 236,00),
            // its theoretical depreciation 875,00, so the operating result gains 361,00; the lease's original
            // value 17 500,00 among the stable uses and 17 500,00 - 5 502,78 = 11 997,22 among the financial
            // debts; the CAF agrees both ways, the functional balance sheet balances, FRNG - BFR = TN.
            $analysis = self::getContainer()->get(FinancialAnalysisReader::class)->read($vasseur, true);
            self::assertSame(123_600, $analysis->retreatments->leasePayments->cents);
            self::assertSame(36_100, $analysis->management?->retreated[5]->change->cents);
            self::assertTrue($analysis->management->cafAgrees());
            self::assertTrue($analysis->functional?->isBalanced());
            self::assertSame(1_199_722, $analysis->retreatments->leaseDebt()->cents);
            self::assertTrue($analysis->functional->workingCapital()->minus($analysis->functional->requirement())->equals($analysis->functional->netCash()));
        });
        self::getContainer()->get(DossierFiles::class)->deleteAll((int) $vasseur->getId());
    }
}
