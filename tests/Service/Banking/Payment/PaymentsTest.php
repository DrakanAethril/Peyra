<?php

declare(strict_types=1);

namespace App\Tests\Service\Banking\Payment;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Document\Document;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Banking\BillRemittance;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Banking\PaymentState;
use App\Enum\Document\DocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Document\DocumentRepository;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Lettering\Lettering;
use App\Service\Banking\BankingRefused;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Banking\Statement\BankStatements;
use App\Service\Banking\Statement\StatementGenerator;
use App\Service\Shared\Money;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The payments' door (step 2.6b) in BuildsLedger's dossier (BQ on 512000, OD, date 15/03/2026,
 * « Proposer »: each entry goes to the brouillard through the gateway, module Banque): an invoice
 * under VAT on receipts paid in two parts - the VAT moved in proportion, the rest on the last -, the
 * cheque remitted, the two payments lettered with it once validated; a bill drawn, remitted for
 * discount; a supplier paid then the payment deleted with its draft; the statement generator
 * writing what the books hold, less what the teacher leaves out, plus the bank's own lines.
 */
final class PaymentsTest extends KernelTestCase
{
    use BuildsLedger;

    public function testAnInvoicePaidInTwoPartsMovesItsVatAndIsLettered(): void
    {
        $dossier = $this->ledgerDossier();
        $payments = self::getContainer()->get(Payments::class);
        $ledger = self::getContainer()->get(Ledger::class);
        // 1 000,00 HT + 200,00 of VAT on receipts.
        $invoice = $this->entry($dossier, 'VTE', '2026-03-02', 'FV-2026-0101', ['411000/C0019 D 1200.00', '706000 C 1000.00', '445800 C 200.00'], true);
        $party = $payments->parties($dossier, PaymentDirection::Receipt)[0];
        self::assertSame('C0019', $party->getCode());
        $open = $payments->openInvoices($party, PaymentDirection::Receipt);
        self::assertSame([[(int) $invoice->getId(), 120_000, 120_000, 20_000]], array_map(static fn ($one): array => [(int) $one->entry->getId(), $one->total->cents, $one->remaining()->cents, $one->pendingVat->cents], $open));

        // 480,00 by transfer: 200 × 480 / 1 200 = 80,00 of VAT becomes due.
        $transfer = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Transfer, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-05'), 'VIR GIRARD', Money::cents(48_000), null, [(int) $invoice->getId()]), 'test');
        $entry = $transfer->getEntry() ?? throw new \LogicException('Proposed to the brouillard.');
        self::assertSame(['BQ', 'VIR GIRARD', AccountingModule::Banking->value, false], [$entry->getJournal()->getCode(), $entry->getDocument(), $entry->getSource(), $entry->isValidated()]);
        self::assertSame([['512000', 48_000, 0], ['411000', 0, 48_000], ['445800', 8_000, 0], ['445710', 0, 8_000]], self::lines($entry));
        self::assertSame(PaymentState::Recorded, $transfer->state());

        // More than what remains is refused, and writes nothing.
        try {
            $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-06'), '1234567', Money::cents(72_001), null, [(int) $invoice->getId()]), 'test');
            self::fail('A payment above what remains due is refused.');
        } catch (BankingRefused $refused) {
            self::assertSame(['amount'], array_keys($refused->errors));
        }

        // The rest, 720,00 by cheque: the VAT left, 120,00; the cheque waits on 511200.
        $cheque = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-06'), '1234567', Money::cents(72_000), null, [(int) $invoice->getId()]), 'test');
        self::assertSame([['511200', 72_000, 0], ['411000', 0, 72_000], ['445800', 12_000, 0], ['445710', 0, 12_000]], self::lines($cheque->getEntry() ?? throw new \LogicException('entry')));
        self::assertSame(PaymentState::ToDeposit, $cheque->state());
        self::assertSame([], $payments->openInvoices($party, PaymentDirection::Receipt));

        // The cheque remitted: REM-0001, the bank debited, 511200 credited.
        $journal = self::getContainer()->get(JournalRepository::class)->findOneByCode($dossier, 'BQ') ?? throw new \LogicException('BQ');
        try {
            $payments->deposit($journal, [(int) $cheque->getId()], new \DateTimeImmutable('2026-03-05'), 'test');
            self::fail('A remittance never precedes its cheque.');
        } catch (BankingRefused $refused) {
            self::assertSame(['date'], array_keys($refused->errors));
        }
        $deposit = $payments->deposit($journal, [(int) $cheque->getId()], new \DateTimeImmutable('2026-03-09'), 'test');
        self::assertSame('REM-0001', $deposit->getReference());
        self::assertSame([['512000', 72_000, 0], ['511200', 0, 72_000]], self::lines($deposit->getEntry() ?? throw new \LogicException('entry')));
        self::assertSame(PaymentState::Deposited, $cheque->state());
        try {
            $payments->delete($cheque, 'test');
            self::fail('A cheque remitted stays.');
        } catch (BankingRefused) {
        }

        // Lettered once validated: the first payment in part, the second completes the group.
        self::assertStringStartsWith('Validez d’abord l’écriture du règlement', (string) $payments->letteringRefusal($transfer));
        $ledger->validate([$entry, $cheque->getEntry() ?? throw new \LogicException('entry')], 'test');
        self::assertNull($payments->letteringRefusal($transfer));
        self::assertTrue($payments->letter($transfer, 'test')->isPartial());
        self::assertSame([], $payments->openInvoices($party, PaymentDirection::Receipt), 'The cheque takes the rest.');
        self::assertFalse($payments->letter($cheque, 'test')->isPartial());
        $customerLine = array_values(array_filter($invoice->getLines(), static fn (EntryLine $line): bool => '411000' === $line->getAccount()->getNumber()))[0];
        self::assertTrue($customerLine->isLettered() && !$customerLine->isPartiallyLettered());
        self::assertSame('Le règlement est déjà lettré.', $payments->letteringRefusal($cheque));
    }

    /** Lettered in part, by the payment or by hand with an entry no payment names, an invoice keeps what is left to pay (step 12.2). */
    public function testAnInvoiceLetteredInPartIsStillToPay(): void
    {
        $dossier = $this->ledgerDossier();
        $payments = self::getContainer()->get(Payments::class);
        $lettering = self::getContainer()->get(Lettering::class);
        $party = $payments->parties($dossier, PaymentDirection::Receipt)[0];
        $left = static fn (): array => array_map(static fn ($one): array => [$one->entry->getDocument(), $one->remaining()->cents, $one->transferredVat->cents], $payments->openInvoices($party, PaymentDirection::Receipt));
        $of = static fn (Entry $entry): array => array_values(array_map(static fn (EntryLine $line): int => (int) $line->getId(), array_filter($entry->getLines(), static fn (EntryLine $line): bool => '411000' === $line->getAccount()->getNumber())));

        $first = $this->entry($dossier, 'VTE', '2026-03-02', 'FV-1', ['411000/C0019 D 1200.00', '706000 C 1000.00', '445800 C 200.00'], true);
        $payment = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Transfer, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-05'), 'VIR 1', Money::cents(48_000), null, [(int) $first->getId()]), 'test');
        self::getContainer()->get(Ledger::class)->validate([$payment->getEntry() ?? throw new \LogicException('entry')], 'test');
        self::assertTrue($payments->letter($payment, 'test')->isPartial());
        self::assertSame([['FV-1', 72_000, 8_000]], $left());

        $second = $this->entry($dossier, 'VTE', '2026-03-03', 'FV-2', ['411000/C0019 D 600.00', '706000 C 500.00', '445800 C 100.00'], true);
        $byHand = $this->entry($dossier, 'BQ', '2026-03-06', 'VIR 2', ['512000 D 240.00', '411000/C0019 C 240.00', '445800 D 40.00', '445710 C 40.00'], true);
        self::assertTrue($lettering->letter($dossier, [...$of($second), ...$of($byHand)], 'test')->isPartial());
        self::assertSame([['FV-1', 72_000, 8_000], ['FV-2', 36_000, 4_000]], $left());
        self::assertSame([], $payments->unmatchedPayments($dossier, PaymentDirection::Receipt), 'Both receipts settle something.');

        // The rest of the second: 360,00, the VAT left, and the group completed.
        $rest = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Transfer, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-09'), 'VIR 3', Money::cents(36_000), null, [(int) $second->getId()]), 'test');
        $entry = $rest->getEntry() ?? throw new \LogicException('entry');
        self::assertSame([['512000', 36_000, 0], ['411000', 0, 36_000], ['445800', 6_000, 0], ['445710', 0, 6_000]], self::lines($entry));
        self::getContainer()->get(Ledger::class)->validate([$entry], 'test');
        self::assertFalse($payments->letter($rest, 'test')->isPartial());
        self::assertSame([['FV-1', 72_000, 8_000]], $left());
    }

    /**
     * A receipt already in the books (steps 9B.7b and 9C.7b): whole, or less the 5 % the buyer keeps on 411700 - the payment is
     * then what was received, its VAT in proportion (200,00 × 1 140 / 1 200 = 190,00). Another amount is not adopted.
     */
    public function testAReceiptOfTheBooksIsAdoptedAtWhatWasReceived(): void
    {
        $dossier = $this->ledgerDossier();
        $payments = self::getContainer()->get(Payments::class);
        $party = $payments->parties($dossier, PaymentDirection::Receipt)[0];
        $number = 200;
        $adopt = function (array $receipt) use ($dossier, $payments, $party, &$number): ?array {
            ++$number;
            $invoice = $this->entry($dossier, 'VTE', '2026-03-02', 'FV-2026-0'.$number, ['411000/C0019 D 1200.00', '706000 C 1000.00', '445800 C 200.00'], true);
            $payment = $payments->adopt($this->entry($dossier, 'BQ', '2026-03-05', 'VIR '.$number, $receipt, true), PaymentMethod::Transfer, $party, $invoice);
            if (null === $payment) {
                return null;
            }
            self::getContainer()->get(EntityManagerInterface::class)->flush();
            self::getContainer()->get(EntityManagerInterface::class)->refresh($payment);
            $allocation = $payment->getAllocations()[0] ?? throw new \LogicException('allocated');

            return [$payment->getAmount()->cents, $allocation->getAmount()->cents, $allocation->getVatTransferred()->cents];
        };

        self::assertSame([120_000, 120_000, 20_000], $adopt(['512000 D 1200.00', '411000/C0019 C 1200.00']));
        self::assertSame([114_000, 114_000, 19_000], $adopt(['512000 D 1140.00', '411700/C0019 D 60.00', '411000/C0019 C 1200.00']));
        self::assertNull($adopt(['512000 D 1140.00', '411000/C0019 C 1140.00']));
        // Unlettered, the two adopted are settled all the same: the 60,00 kept are due on 411700, not on the invoice (review 9C.R1).
        self::assertSame(['FV-2026-0203'], array_map(static fn ($open): string => $open->entry->getDocument(), array_values(array_filter($payments->openInvoices($party, PaymentDirection::Receipt), static fn ($open): bool => str_starts_with($open->entry->getDocument(), 'FV-2026-02')))));
        self::assertSame([(int) $party->getId() => 114_000], array_map(static fn ($amount): int => $amount->cents, $payments->unmatchedPayments($dossier, PaymentDirection::Receipt)), 'The receipt not adopted alone settles nothing.');
    }

    /**
     * Two payments of the same invoice at the same moment (review 2.12a): record() reads what is left
     * to pay under a lock on the third party's row, taken before it reads the open invoices, inside
     * the transaction that writes the entry and the payment; the remittance of cheques locks its
     * journal, the remittance of a bill the bill itself.
     */
    public function testThePaymentsReadWhatIsLeftUnderALock(): void
    {
        $dossier = $this->ledgerDossier();
        $payments = self::getContainer()->get(Payments::class);
        $invoice = $this->entry($dossier, 'VTE', '2026-03-02', 'FV-2026-0103', ['411000/C0019 D 600.00', '706000 C 500.00', '445710 C 100.00'], true);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');

        $queries->reset();
        $cheque = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-05'), '7654321', Money::cents(60_000), null, [(int) $invoice->getId()]), 'test');
        $sql = self::statements($queries);
        $lock = self::firstIndex($sql, '/FROM third_party .* FOR UPDATE/i');
        self::assertNotNull($lock, 'The third party’s row is locked.');
        self::assertLessThan(self::firstIndex($sql, '/FROM entry_line /i'), $lock, 'Before the open invoices are read.');
        self::assertLessThan(self::firstIndex($sql, '/INSERT INTO payment /i'), self::firstIndex($sql, '/INSERT INTO entry /i'), 'The entry and the payment in one transaction.');
        self::assertSame([], $payments->openInvoices($cheque->getThirdParty(), PaymentDirection::Receipt), 'The invoice is settled, once.');

        $journal = self::getContainer()->get(JournalRepository::class)->findOneByCode($dossier, 'BQ') ?? throw new \LogicException('BQ');
        $queries->reset();
        $payments->deposit($journal, [(int) $cheque->getId()], new \DateTimeImmutable('2026-03-09'), 'test');
        self::assertNotNull(self::firstIndex(self::statements($queries), '/FROM journal .* FOR UPDATE/i'), 'The journal’s row is locked.');
        try {
            $payments->deposit($journal, [(int) $cheque->getId()], new \DateTimeImmutable('2026-03-09'), 'test');
            self::fail('A cheque is remitted once.');
        } catch (BankingRefused $refused) {
            self::assertSame(['cheques'], array_keys($refused->errors));
        }
    }

    /** @return list<string> */
    private static function statements(DebugDataHolder $queries): array
    {
        $sql = [];
        foreach ($queries->getData()['default'] ?? [] as $query) {
            $sql[] = (string) $query['sql'];
        }

        return $sql;
    }

    /** @param list<string> $sql */
    private static function firstIndex(array $sql, string $pattern): ?int
    {
        foreach ($sql as $i => $statement) {
            if (1 === preg_match($pattern, $statement)) {
                return $i;
            }
        }

        return null;
    }

    public function testABillIsDrawnAndDiscountedAndASupplierPaymentIsDeleted(): void
    {
        $dossier = $this->ledgerDossier();
        $payments = self::getContainer()->get(Payments::class);
        $invoice = $this->entry($dossier, 'VTE', '2026-03-02', 'FV-2026-0102', ['411000/C0019 D 5000.00', '706000 C 4166.67', '445710 C 833.33'], true);

        try {
            $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Bill, 'C0019', 'BQ', new \DateTimeImmutable('2026-03-03'), 'LCR-0001', Money::cents(500_000), null, [(int) $invoice->getId()]), 'test');
            self::fail('A bill is drawn in a general journal, with its due date.');
        } catch (BankingRefused $refused) {
            self::assertSame(['journal', 'dueOn'], array_keys($refused->errors));
        }
        $bill = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Bill, 'C0019', 'OD', new \DateTimeImmutable('2026-03-03'), 'LCR-0001', Money::cents(500_000), new \DateTimeImmutable('2026-04-30'), [(int) $invoice->getId()]), 'test');
        self::assertSame([['413000', 500_000, 0], ['411000', 0, 500_000]], self::lines($bill->getEntry() ?? throw new \LogicException('entry')));
        self::assertSame(PaymentState::InPortfolio, $bill->state());

        $journal = self::getContainer()->get(JournalRepository::class)->findOneByCode($dossier, 'BQ') ?? throw new \LogicException('BQ');
        try {
            $payments->remit($bill, BillRemittance::Discount, $journal, new \DateTimeImmutable('2026-03-10'), Money::cents(500_000), Money::zero(), Money::zero(), 'test');
            self::fail('Charges above the bill are refused.');
        } catch (BankingRefused $refused) {
            self::assertSame(['interest'], array_keys($refused->errors));
        }
        // 5 000,00 − 41,67 − 12,00 − 2,40 = 4 943,93 credited by the bank.
        $payments->remit($bill, BillRemittance::Discount, $journal, new \DateTimeImmutable('2026-03-10'), Money::cents(4_167), Money::cents(1_200), Money::cents(240), 'test');
        self::assertSame(PaymentState::Discounted, $bill->state());
        self::assertSame([['512000', 494_393, 0], ['661600', 4_167, 0], ['627500', 1_200, 0], ['445660', 240, 0], ['413000', 0, 500_000]], self::lines($bill->getRemittanceEntry() ?? throw new \LogicException('entry')));

        // A supplier paid on account, then the payment taken back with its draft.
        $supplier = $payments->record($dossier, new PaymentRequest(PaymentDirection::Disbursement, PaymentMethod::Transfer, 'F0001', 'BQ', new \DateTimeImmutable('2026-03-11'), 'VIR-0311', Money::cents(30_000)), 'test');
        self::assertSame([['401000', 30_000, 0], ['512000', 0, 30_000]], self::lines($supplier->getEntry() ?? throw new \LogicException('entry')));
        $entryId = (int) $supplier->getEntry()->getId();
        $payments->delete($supplier, 'test');
        self::assertNull(self::getContainer()->get('doctrine')->getManager()->find(Entry::class, $entryId));
    }

    /**
     * Review 2.12a: a supplier's bill (« effet à payer ») moves the debt from 401 to 403, then the
     * bank pays it at its due date; a customer's bill at collection comes back unpaid - the customer
     * owes it again on 411, the bank charges its fees -, once.
     */
    public function testABillPayableIsPaidAtItsDueDateAndABillReceivableComesBackUnpaid(): void
    {
        $dossier = $this->ledgerDossier();
        $payments = self::getContainer()->get(Payments::class);
        $journal = self::getContainer()->get(JournalRepository::class)->findOneByCode($dossier, 'BQ') ?? throw new \LogicException('BQ');

        $purchase = $this->entry($dossier, 'ACH', '2026-03-02', 'FA-2603-0201', ['601000 D 1000.00', '445660 D 200.00', '401000/F0001 C 1200.00'], true);
        $payable = $payments->record($dossier, new PaymentRequest(PaymentDirection::Disbursement, PaymentMethod::Bill, 'F0001', 'OD', new \DateTimeImmutable('2026-03-04'), 'LCR-F-0001', Money::cents(120_000), new \DateTimeImmutable('2026-04-30'), [(int) $purchase->getId()]), 'test');
        self::assertSame([['401000', 120_000, 0], ['403000', 0, 120_000]], self::lines($payable->getEntry() ?? throw new \LogicException('entry')));
        self::assertSame('2026-04-30', $payable->getEntry()->getLines()[1]->getDueDate()?->format('Y-m-d'));
        self::assertSame(PaymentState::ToPay, $payable->state());
        try {
            $payments->remit($payable, BillRemittance::Discount, $journal, new \DateTimeImmutable('2026-04-30'), Money::zero(), Money::zero(), Money::zero(), 'test');
            self::fail('A bill payable is not discounted.');
        } catch (BankingRefused) {
        }
        $payments->remit($payable, BillRemittance::Payment, $journal, new \DateTimeImmutable('2026-04-30'), Money::zero(), Money::zero(), Money::zero(), 'test');
        self::assertSame(PaymentState::PaidAtDue, $payable->state());
        self::assertSame([['403000', 120_000, 0], ['512000', 0, 120_000]], self::lines($payable->getRemittanceEntry() ?? throw new \LogicException('entry')));

        $sale = $this->entry($dossier, 'VTE', '2026-03-02', 'FV-2026-0104', ['411000/C0019 D 2400.00', '706000 C 2000.00', '445710 C 400.00'], true);
        $bill = $payments->record($dossier, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Bill, 'C0019', 'OD', new \DateTimeImmutable('2026-03-03'), 'LCR-0002', Money::cents(240_000), new \DateTimeImmutable('2026-03-31'), [(int) $sale->getId()]), 'test');
        try {
            $payments->dishonour($bill, $journal, new \DateTimeImmutable('2026-03-31'), Money::zero(), 'test');
            self::fail('A bill in the portfolio is not returned unpaid.');
        } catch (BankingRefused) {
        }
        $payments->remit($bill, BillRemittance::Collection, $journal, new \DateTimeImmutable('2026-03-05'), Money::zero(), Money::zero(), Money::zero(), 'test');
        $payments->dishonour($bill, $journal, new \DateTimeImmutable('2026-03-31'), Money::cents(1_500), 'test');
        self::assertSame(PaymentState::Dishonoured, $bill->state());
        // At collection the bank never credited it: 511300 is cleared, the fees leave the bank.
        self::assertSame([['411000', 240_000, 0], ['627500', 1_500, 0], ['511300', 0, 240_000], ['512000', 0, 1_500]], self::lines($bill->getDishonourEntry() ?? throw new \LogicException('entry')));
        $party = $payments->parties($dossier, PaymentDirection::Receipt)[0];
        self::assertSame([240_000], array_map(static fn ($one): int => $one->remaining()->cents, $payments->openInvoices($party, PaymentDirection::Receipt)), 'The customer owes the bill again.');
        $this->expectException(BankingRefused::class);
        $payments->dishonour($bill, $journal, new \DateTimeImmutable('2026-03-31'), Money::zero(), 'test');
    }

    public function testTheGeneratorWritesTheBooksLessWhatIsLeftOutPlusTheBanksLines(): void
    {
        $dossier = $this->ledgerDossier();
        $customer = $this->entry($dossier, 'BQ', '2026-03-03', 'VIR-DUMA', ['512000 D 4320.00', '411000/C0019 C 4320.00'], true, 'Virement Dumas');
        $cheque = $this->entry($dossier, 'BQ', '2026-03-12', 'CHQ-7702219', ['401000/F0001 D 3248.40', '512000 C 3248.40'], false, 'Chèque Scierie');
        $journal = self::getContainer()->get(JournalRepository::class)->findOneByCode($dossier, 'BQ') ?? throw new \LogicException('BQ');
        $generator = self::getContainer()->get(StatementGenerator::class);
        $defaults = self::getContainer()->get(BankStatements::class)->defaults($journal);

        $rows = $generator->rows($journal, $defaults['from'], $defaults['to']);
        self::assertSame([['VIREMENT DUMAS', 432_000], ['CHEQUE SCIERIE', -324_840]], array_map(static fn ($row): array => [$row->label, $row->amount->cents], $rows));

        try {
            $generator->generate($journal, $defaults['from'], $defaults['to'], [], Money::zero(), Money::zero(), [['date' => new \DateTimeImmutable('2026-04-02'), 'label' => 'VIR X', 'amount' => Money::cents(100), 'error' => null]], 'test');
            self::fail('An unexpected transfer outside the statement is refused.');
        } catch (BankingRefused $refused) {
            self::assertSame(['extra.0.date'], array_keys($refused->errors));
        }

        // The cheque not yet debited is left out; 24,00 of fees, 3,15 of agios, an unexpected transfer.
        $statement = $generator->generate($journal, $defaults['from'], $defaults['to'], [$rows[0]->key], Money::cents(2_400), Money::cents(315), [['date' => new \DateTimeImmutable('2026-03-20'), 'label' => 'Vir sépa Mairie', 'amount' => Money::cents(15_000), 'error' => null]], 'test');
        self::assertSame([
            ['2026-03-03', 'VIREMENT DUMAS', 432_000],
            ['2026-03-20', 'VIR SEPA MAIRIE', 15_000],
            ['2026-03-31', 'FRAIS TENUE DE COMPTE', -2_400],
            ['2026-03-31', 'AGIOS ARRETE DE COMPTE', -315],
        ], array_map(static fn ($line): array => [$line->getDate()->format('Y-m-d'), $line->getLabel(), $line->getAmount()->cents], $statement->getLines()));
        // 4 320,00 + 150,00 − 24,00 − 3,15 = 4 442,85.
        self::assertSame(444_285, $statement->getClosingBalance()->cents);
        self::assertSame(1, $statement->getNumber());
        self::assertNotNull($customer->getId());
        self::assertNotNull($cheque->getId());

        // Review 2.12a: on its bank's paper, into the inbox as a pièce « Relevé bancaire ».
        $pieces = array_values(array_filter(self::getContainer()->get(DocumentRepository::class)->findByDossier($dossier), static fn (Document $piece): bool => DocumentType::BankStatement === $piece->getType()));
        self::assertCount(1, $pieces);
        self::assertSame('Releve BQ 2026-03 n01.pdf', $pieces[0]->getFileName());
        self::assertStringStartsWith('%PDF', self::getContainer()->get(DossierFiles::class)->read((int) $dossier->getId(), $pieces[0]->getFileKey()));
        self::getContainer()->get(DossierFiles::class)->deleteAll((int) $dossier->getId());
    }

    /** @return list<array{string, int, int}> */
    private static function lines(Entry $entry): array
    {
        return array_map(static fn (EntryLine $line): array => [$line->getAccount()->getNumber(), $line->getDebit()->cents, $line->getCredit()->cents], $entry->getLines());
    }
}
