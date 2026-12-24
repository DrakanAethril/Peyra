<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Copy;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceResponseDelivery;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\EInvoicing\EReportingPreparation;
use App\Entity\Identity\User;
use App\Entity\Sales\TillReport;
use App\Entity\Tax\CorporateTaxReturn;
use App\Entity\Tax\LiasseFiling;
use App\Entity\Tax\VatFiling;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\EntryState;
use App\Enum\Banking\BillRemittance;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Document\DocumentType;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\CompanySize;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\Tax\VatRegime;
use App\Enum\ThirdParty\PaymentMethod;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\Tax\CorporateTaxReturnRepository;
use App\Service\Accounting\Entry\GridGroup;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Accounting\Entry\PendingEntries;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Banking\Proposal\PaymentProposals;
use App\Service\Document\Documents;
use App\Service\Document\VatLine;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\Inventory\Stock\StockCounts;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Shared\Storage\DossierFiles;
use App\Service\Tax\Liasse\Liasses;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
use App\Tests\Support\CanonicalDossierExport;
use App\Tests\Support\DossierFixtures;
use App\Tests\Support\SocialFilingFixtures;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The completeness test of the dossier copier (README of the plan, § 8): the demonstration
 * dossier, given what it lacks for every table to hold rows (a pending entry rewriting a draft, a
 * reversal, a moved date, a pièce and its file), copied, then both copies compared through their canonical
 * exports. A new DossierOwned entity fails it until the source holds rows of it and the copy
 * reproduces them; a column holding a file's key without its mark fails it too.
 */
final class DossierCopierTest extends KernelTestCase
{
    use SocialFilingFixtures;

    private Dossier $source;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $at = new \DateTimeImmutable('2026-11-28 09:00');
        // The demonstration's DPAE reads the regulatory delays (step 4.2b), as production syncs them before installing it.
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $this->source = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:copieur', 'prof.copieur', 'Prof Copieur', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        $entityManager->persist($this->teacher);
        $entityManager->flush();

        self::getContainer()->get(DossierContext::class)->within($this->source, function () use ($entityManager, $at): void {
            $journals = self::getContainer()->get(JournalRepository::class);
            $march = self::getContainer()->get(PeriodRepository::class)->findAt($this->source, new \DateTimeImmutable('2026-03-15'));
            $purchases = $journals->findOneByCode($this->source, 'ACH');
            self::assertNotNull($march);
            self::assertNotNull($purchases);
            $entries = self::getContainer()->get(EntryRepository::class);
            $draft = $entries->findDrafts($purchases, $march)[0] ?? throw new \LogicException('The demonstration has drafts in ACH.');
            // A person's pending work: the draft being rewritten, and a new entry left unbalanced.
            self::getContainer()->get(PendingEntries::class)->keep($purchases, $march, $this->teacher, [
                new GridGroup('a', $draft->getId(), '2026-03-20', $draft->getDocument(), [new GridLine('606100', '', 'Fournitures', 1000), new GridLine('401000', '', 'Fournitures', 0, 1000)]),
                new GridGroup('b', null, '2026-03-21', 'F-NEW', [new GridLine('606100', '', 'Laissée', 500)]),
            ], null, $at);
            $entityManager->flush();
            // A reversal: an entry pointing at another of its table.
            $validated = array_values(array_filter($entries->findInJournalPeriod($purchases, $march), static fn (Entry $entry): bool => EntryState::Validated === $entry->getState()))[0];
            self::getContainer()->get(Ledger::class)->reverse($validated, new \DateTimeImmutable('2026-03-31'), $this->teacher);
            // The demonstration's payslips are validated - frozen - and their months closed up to March (review 4.7a);
            // April's, the month paid, with its elements and a value forced (steps 4.4a and 4.4b), validated too.
            $lefevre = self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($this->source, 'S003') ?? throw new \LogicException('The demonstration has S003.');
            $book = self::getContainer()->get(PayslipBook::class);
            $payslip = $book->record($lefevre, $book->month($this->source), new PayslipElements(rates: ['1010' => BigDecimal::of('3')]), new PayslipAdjustments(forced: ['1000' => new PayslipForcing(base: BigDecimal::of('140'))]));
            $entityManager->flush();
            self::assertNull($book->validate($payslip, $this->teacher));
            $entityManager->flush();
            // A physical inventory validated (step 2.5b): its gap an adjustment that names it.
            $counts = self::getContainer()->get(StockCounts::class);
            $count = $counts->open($this->source, new \DateTimeImmutable('2026-03-31'), 'Dépôt principal', $this->teacher);
            $lines = $count->getLines();
            $lines[0] = $lines[0]->withCount($counts->theoretical($count)[0]->plus(1), 'Lot retrouvé');
            $counts->save($count, $lines, $this->teacher);
            $counts->validate($count, Assistance::at(AssistanceLevel::Warnings), $this->teacher);
            // Payments (step 2.6b): a cheque settling an invoice, remitted; a bill drawn, remitted for collection.
            $payments = self::getContainer()->get(Payments::class);
            $invoice = self::getContainer()->get(EntryRepository::class)->findByDocumentReference($this->source, 'FV-2026-0003')[0] ?? throw new \LogicException('The demonstration has FV-2026-0003.');
            $cheque = $payments->record($this->source, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0003', 'BQ1', new \DateTimeImmutable('2026-03-17'), '4471230', Money::cents(100_000), null, [(int) $invoice->getId()]), $this->teacher);
            $bank = $journals->findOneByCode($this->source, 'BQ1') ?? throw new \LogicException('BQ1');
            $payments->deposit($bank, [(int) $cheque->getId()], new \DateTimeImmutable('2026-03-18'), $this->teacher);
            $bill = $payments->record($this->source, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Bill, 'C0003', 'OD', new \DateTimeImmutable('2026-03-19'), 'LCR-0001', Money::cents(50_000), new \DateTimeImmutable('2026-04-30'), [(int) $invoice->getId()]), $this->teacher);
            $payments->remit($bill, BillRemittance::Collection, $bank, new \DateTimeImmutable('2026-03-20'), Money::zero(), Money::zero(), Money::zero(), $this->teacher);
            // The bon à payer of a supplier's invoice (step 2.7).
            $proposals = self::getContainer()->get(PaymentProposals::class);
            $proposals->approve($this->source, [($proposals->rows($this->source, null)[0] ?? throw new \LogicException('The demonstration owes its suppliers.'))->id()], true, $this->teacher);
            // The VAT settings and January's return (step 3.1a).
            $vat = self::getContainer()->get(VatReturns::class);
            $vat->saveSettings($this->source, VatRegime::NormalMonthly, false, '100', $this->teacher);
            $bench = $vat->workbench($this->source, $vat->period($this->source, new \DateTimeImmutable('2026-01-01')) ?? throw new \LogicException('January is a VAT period.'));
            $vat->record($this->source, $bench, $bench->computation->values, true, false, $this->teacher);
            // January's return filed on the simulated tax portal (step 3.2).
            $filing = self::getContainer()->get(VatFilings::class)->file($this->source, $vat->workbench($this->source, $bench->period), $this->teacher);
            \assert($filing instanceof VatFiling);
            // The tax return (step 3.7b): a case typed with its justification, and a filing frozen.
            $exercise = self::getContainer()->get(Liasses::class)->exercise($this->source) ?? throw new \LogicException('The demonstration has its exercise.');
            $return = self::getContainer()->get(CorporateTaxReturnRepository::class)->findOne($this->source, $exercise);
            if (null === $return) {
                $return = new CorporateTaxReturn($this->source, $exercise);
                $entityManager->persist($return);
            }
            $return->recordLiasseLines(['BX' => ['amount' => 1, 'note' => 'Essai']]);
            $entityManager->persist(new LiasseFiling($return, '2065-2027-000001', new \DateTimeImmutable('2027-03-15'), ['FD' => 100, 'BX' => 1], ['BX' => 'Essai']));
            // The e-invoicing settings (step 6.3a): the demonstration has none until 6.3k.
            $einvoicing = new EInvoicingSettings($this->source);
            $einvoicing->describe(CompanySize::Small, new \DateTimeImmutable('2027-01-04'), null, 'Plateforme agréée simulée', '0238');
            $entityManager->persist($einvoicing);
            // An invoice deposited on the simulated platform (step 6.3d; the demonstration validates no invoice, so a validated document of its sales stands for one): its row, its status and its Factur-X’s file.
            $sale = null;
            foreach (self::getContainer()->get(SalesDocumentRepository::class)->findOfTypes($this->source, SalesDocumentType::cases()) as $candidate) {
                if (!$candidate->isDraft() && null !== $candidate->getNumber()) {
                    $sale = $candidate;
                    break;
                }
            }
            \assert(null !== $sale, 'The demonstration has a validated sales document.');
            $key = self::getContainer()->get(DossierFiles::class)->storeContents((int) $this->source->getId(), 'einvoices', 'pdf', "%PDF-1.4\n%%EOF\n");
            $einvoice = EInvoice::issued($sale, (string) $sale->getNumber(), $sale->getDate(), '999412736', '512904331', '<rsm:CrossIndustryInvoice/>', $key, 'FX-2026-000001', new \DateTimeImmutable('2026-02-27'), $this->teacher, new \DateTimeImmutable('2026-11-28 10:00'));
            $entityManager->persist($einvoice);
            $entityManager->persist(new EInvoiceStatus($einvoice, LifecycleStatus::Deposited, new \DateTimeImmutable('2026-02-27'), StatusEmitter::Platform));
            $approved = new EInvoiceStatus($einvoice, LifecycleStatus::Approved, new \DateTimeImmutable('2026-03-02'), StatusEmitter::Buyer, null, null, null, $this->teacher);
            $entityManager->persist($approved);
            $entityManager->persist(EInvoiceResponseDelivery::written($approved, 'r1', new \DateTimeImmutable('2026-03-02'), new \DateTimeImmutable('2026-03-02')));
            // The e-reporting of the transactions (step 6.3h): a period's draft and a transmission rejected.
            $preparation = new EReportingPreparation($this->source, EReportingKind::Transactions, new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-02-27'));
            $preparation->save(['F0006|HAR-2026-0041' => 'LB'], new \DateTimeImmutable('2026-02-27'), $this->teacher);
            $entityManager->persist($preparation);
            $entityManager->persist(new EReportingFiling($this->source, EReportingKind::Transactions, new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-02-10'), 'ER-2026-000001', new EReportingContent('999412736', true, [], []), new \DateTimeImmutable('2026-02-27'), new \DateTimeImmutable('2026-02-20'), [new PortalFault('REJ_PER', 'Période non terminée.', 'Essai.')], $this->teacher));
            // A till's day (step 9D.B): the demonstration has no till that keeps them.
            $entityManager->persist(new TillReport($this->source, 'Z-2026-0001', new \DateTimeImmutable('2026-02-27'), ['S' => [new VatLine('10', Money::cents(10_000), Money::cents(1_000))]], Money::cents(1_200), null));
            // The DSN of a month filed on the simulated social portal, then rejected once replaced (step 13.1): rows of their own, naming each other by number.
            $entityManager->persist(self::monthlyFiling($this->source, '2026-02-10'));
            $entityManager->persist(self::monthlyFiling($this->source, '2026-02-12', 2, [SocialAnomalyCode::NirMissing], 'DSN-2026-000001'));
            $entityManager->persist(self::leaveFiling($this->source, 'DSN-2026-000003'));
        });
        self::getContainer()->get(DossierDates::class)->move($this->source, new \DateTimeImmutable('2026-02-28'), $this->teacher, $at);
        $entityManager->flush();
        // A pièce: a row of its own and a file whose key the copy rewrites; and its doublon, which names it.
        $path = tempnam(sys_get_temp_dir(), 'piece');
        \assert(\is_string($path));
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        self::getContainer()->get(DossierContext::class)->within($this->source, function () use ($entityManager, $path): void {
            $documents = self::getContainer()->get(Documents::class);
            $first = $documents->deposit($this->source, new UploadedFile($path, 'FA-2603-0112.pdf', null, null, true), DocumentType::PurchaseInvoice, $this->teacher);
            $entityManager->flush();
            $documents->secondArrival($first, $this->teacher);
            $entityManager->flush();
            @unlink($path);
            // A supplier's Factur-X the platform made available (step 6.3f): the pièce carries its XML, the received invoice shares its file.
            $facturX = tempnam(sys_get_temp_dir(), 'facturx');
            \assert(\is_string($facturX));
            file_put_contents($facturX, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
            $xml = (string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/EInvoicing/FA-2611-0457.xml');
            $piece = $documents->deposit($this->source, new UploadedFile($facturX, 'FA-2611-0457.pdf', null, null, true), DocumentType::PurchaseInvoice, $this->teacher);
            $piece->carryEInvoice($xml);
            $entityManager->flush();
            @unlink($facturX);
            $received = EInvoice::received($piece, 'FA-2611-0457', new \DateTimeImmutable('2026-11-12'), '512904337', '999412736', $xml, 'FX-2026-000002', new \DateTimeImmutable('2026-02-28'), new \DateTimeImmutable('2026-11-28 10:00'));
            $entityManager->persist($received);
            $entityManager->persist(new EInvoiceStatus($received, LifecycleStatus::Deposited, new \DateTimeImmutable('2026-02-28'), StatusEmitter::Platform));
            $entityManager->flush();
        });
    }

    public function testASnapshotReproducesEveryTableOfTheDossier(): void
    {
        $copy = $this->emptyDossier(DossierKind::Snapshot, null);

        $report = self::getContainer()->get(DossierCopier::class)->copy($this->source, $copy, CopyKind::Snapshot);

        $export = $this->export();
        self::assertSame($export->of($this->source), $export->of($copy));
        self::assertSame(1, $report->rowsOf('pending_entry'));
        self::assertSame(24, $report->files, 'The demonstration’s fourteen pièces of January (review 2.12a), its six of April (review 2.12b: five and a doublon), the pièce’s file and its doublon’s, the Factur-X deposited, the Factur-X received (one file for its pièce and its invoice).');
        self::assertSame($this->source->getCompany()->getSiret(), $copy->getCompany()->getSiret());
        self::assertSame('pcg-2026', $copy->getChartCode());
        // Their files, under its own prefix.
        $files = self::getContainer()->get(DossierFiles::class);
        // The received invoice keeps the file of its pièce (step 6.3f).
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(1, self::rowCount($connection->fetchOne('SELECT COUNT(*) FROM einvoice e JOIN document d ON d.id = e.document_id WHERE e.dossier_id = ? AND d.dossier_id = ? AND e.pdf_key = d.file_key', [$copy->getId(), $copy->getId()])));
        self::assertSame(24, $files->deleteAll((int) $copy->getId()));
    }

    public function testATemplateCopyLeavesThePendingWorkBehind(): void
    {
        $copy = $this->emptyDossier(DossierKind::Template, $this->teacher);

        $report = self::getContainer()->get(DossierCopier::class)->copy($this->source, $copy, CopyKind::Template);

        $export = $this->export();
        $expected = $export->of($this->source, CopyKind::Template);
        self::assertArrayNotHasKey('pending_entry', $expected);
        self::assertSame($expected, $export->of($copy, CopyKind::Template));
        self::assertSame(0, $report->rowsOf('pending_entry'));
        self::assertSame([], $export->of($copy)['pending_entry']);
        self::assertSame(0, $report->rowsOf('dossier_date_change'), 'L’historique de la date n’est jamais copié.');
    }

    public function testTheSourceHoldsRowsOfEveryTableTheCopierKnows(): void
    {
        $plan = self::getContainer()->get(CopyPlan::class);
        $export = $this->export()->of($this->source);
        $connection = self::getContainer()->get(Connection::class);

        foreach ($plan->tables(CopyKind::Snapshot) as $table) {
            self::assertNotEmpty($export[$table->table], $table->table.' : ajoutez-en au dossier de démonstration ou à ce test, que la copie en soit éprouvée.');
            foreach ($table->selfReferences as $column) {
                self::assertGreaterThan(0, self::rowCount($connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE dossier_id = ? AND %s IS NOT NULL', $table->table, $column), [$this->source->getId()])), $table->table.'.'.$column.' : aucune ligne ne s’en sert.');
            }
        }
        foreach ([...array_keys(CopyPlan::NOT_COPIED), ...CopyPlan::PENDING_WORK] as $entity) {
            self::assertTrue((new \ReflectionClass($entity))->implementsInterface(DossierOwned::class), $entity);
        }
        self::assertCount(\count($plan->ownedTables()), [...$plan->tables(CopyKind::Snapshot), ...array_keys(CopyPlan::NOT_COPIED)]);
    }

    public function testNoColumnHoldsAFileKeyWithoutItsMark(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $prefix = DossierFiles::prefix((int) $this->source->getId());
        $unmarked = [];
        foreach (self::getContainer()->get(CopyPlan::class)->tables(CopyKind::Snapshot) as $table) {
            foreach ($table->columns as $column) {
                if (!$table->isPlain($column)) {
                    continue;
                }
                $count = self::rowCount($connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE dossier_id = ? AND CAST(%s AS CHAR) LIKE ?', $table->table, $connection->quoteSingleIdentifier($column)), [$this->source->getId(), $prefix.'%']));
                if ($count > 0) {
                    $unmarked[] = $table->table.'.'.$column;
                }
            }
        }

        self::assertSame([], $unmarked, 'Ces colonnes tiennent la clé d’un fichier du dossier : marquez-les #[DossierFileKey].');
    }

    public function testACopyLandsOnlyInAnEmptyDossierAndTheEraserEmptiesIt(): void
    {
        $copier = self::getContainer()->get(DossierCopier::class);
        $eraser = self::getContainer()->get(DossierEraser::class);
        $export = $this->export();
        $copy = $this->emptyDossier(DossierKind::Snapshot, null);
        $copier->copy($this->source, $copy, CopyKind::Snapshot);

        try {
            $copier->copy($this->source, $copy, CopyKind::Snapshot);
            self::fail('Une copie ne se pose pas sur un dossier qui a déjà un contenu.');
        } catch (\LogicException) {
        }

        $deleted = $eraser->eraseContent($copy);
        self::assertGreaterThan(0, $deleted['entry_line']);
        self::assertSame(array_map(static fn (): array => [], $export->of($copy)), $export->of($copy));
        // The way back from a restore point: erased, then copied again.
        $copier->copy($this->source, $copy, CopyKind::Snapshot);
        self::assertSame($export->of($this->source), $export->of($copy));
    }

    /** A Sage deposit (lot 8) is read, never copied: neither distributed, nor a restore point, nor duplicated. */
    public function testASageDepositIsNeverTheSourceOfACopy(): void
    {
        $copier = self::getContainer()->get(DossierCopier::class);
        $deposit = $this->emptyDossier(DossierKind::SageDeposit, null);
        $copier->copy($this->source, $deposit, CopyKind::Template);
        $target = $this->emptyDossier(DossierKind::Template, $this->teacher);

        foreach (CopyKind::cases() as $kind) {
            try {
                $copier->copy($deposit, $target, $kind);
                self::fail('Un dépôt Sage ne se copie pas.');
            } catch (\LogicException $refused) {
                self::assertStringContainsString('Sage deposit', $refused->getMessage());
            }
        }
        self::assertSame(array_map(static fn (): array => [], $this->export()->of($target)), $this->export()->of($target));
    }

    public function testDeletingADossierDeletesItsRowsAndLeavesTheSourceAsItWas(): void
    {
        $export = $this->export();
        $before = $export->of($this->source);
        $copy = $this->emptyDossier(DossierKind::Template, $this->teacher);
        self::getContainer()->get(DossierCopier::class)->copy($this->source, $copy, CopyKind::Template);
        $id = (int) $copy->getId();
        self::getContainer()->get(DossierDates::class)->move($copy, new \DateTimeImmutable('2026-03-31'), $this->teacher, new \DateTimeImmutable('2026-11-28 10:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::getContainer()->get(DossierEraser::class)->deleteDossier($copy);

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(0, self::rowCount($connection->fetchOne('SELECT COUNT(*) FROM dossier WHERE id = ?', [$id])));
        foreach (self::getContainer()->get(CopyPlan::class)->ownedTables() as $table) {
            self::assertSame(0, self::rowCount($connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE dossier_id = ?', $table->table), [$id])), $table->table);
        }
        self::assertFalse(self::getContainer()->get(DossierFiles::class)->deleteAll($id) > 0);
        self::assertSame($before, $export->of($this->source));
    }

    private static function rowCount(mixed $value): int
    {
        return \is_int($value) || (\is_string($value) && ctype_digit($value)) ? (int) $value : throw new \UnexpectedValueException('A count.');
    }

    private function export(): CanonicalDossierExport
    {
        return new CanonicalDossierExport(self::getContainer()->get(Connection::class), self::getContainer()->get(CopyPlan::class), self::getContainer()->get(DossierCopier::class));
    }

    private function emptyDossier(DossierKind $kind, ?User $owner): Dossier
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $dossier = new Dossier($kind, DossierFixtures::company('Autre société'), new \DateTimeImmutable('2026-01-31'), $owner, null, new \DateTimeImmutable('2026-11-28 09:30'), $this->teacher);
        $entityManager->persist($dossier);
        $entityManager->flush();

        return $dossier;
    }
}
