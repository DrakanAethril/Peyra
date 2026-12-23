<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Lettering\Lettering;
use App\Service\Dossier\Exercises;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Tax\Vat\VatCheck;
use App\Service\Tax\Vat\VatDoubt;
use App\Service\Tax\Vat\VatReturns;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A receipt typed bank against customer while its invoice's VAT waits on 445800 (step 11.2b), read in the
 * books. One invoice of services, FV-1 of February: 3 000,00 and 600,00 of VAT waiting, 3 600,00 owed.
 */
final class VatLeftWaitingTest extends KernelTestCase
{
    use BuildsLedger;

    private Dossier $dossier;
    private Entry $invoice;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $this->dossier = $this->ledgerDossier();
        $this->invoice = $this->entry($this->dossier, 'VTE', '2026-02-10', 'FV-1', ['411000/C0019 D 3600.00', '706000 C 3000.00', '445800 C 600.00'], true);
    }

    /** Paid whole, the invoice of that very amount: 3 000,00 of base due, in no line. */
    public function testAWholePaymentWithoutItsVat(): void
    {
        $this->receipt('3600.00');
        $check = $this->march();
        self::assertSame([300000, 300000, ['BQ-1']], [$check->accounting, $check->unread, $check->documents]);
        self::assertFalse($check->isOk());
    }

    /** Half of it, the customer owing nothing else: 1 500,00. Then the VAT moved as it should: nothing to say. */
    public function testAPartialPayment(): void
    {
        $receipt = $this->receipt('1800.00');
        self::assertSame([150000, false], [$this->march()->unread, $this->march()->isOk()]);

        self::getContainer()->get(Ledger::class)->reverse($receipt, new \DateTimeImmutable('2026-03-12'), 'test');
        $this->entry($this->dossier, 'BQ', '2026-03-12', 'BQ-2', ['512000 D 1800.00', '411000/C0019 C 1800.00', '445800 D 300.00', '445710 C 300.00'], true);
        self::assertSame([150000, 0, true], [$this->march()->accounting, $this->march()->unread, $this->march()->isOk()]);
    }

    /** Goods also owed, their VAT collected on delivery: a payment of another amount may be theirs - silent until lettered. */
    public function testADoubtSaysNothingUntilTheLettering(): void
    {
        $this->entry($this->dossier, 'VTE', '2026-02-12', 'FV-2', ['411000/C0019 D 1200.00', '701000 C 1000.00', '445710 C 200.00'], true);
        $receipt = $this->receipt('1800.00');
        self::assertTrue($this->march()->isOk());
        self::assertSame(['BQ-1' => VatDoubt::SeveralInvoices], $this->doubts('2026-03-01'), 'Le doute est dit, sans refuser.');

        $lines = [$receipt->getLines()[1]->getId(), $this->invoice->getLines()[0]->getId()];
        self::getContainer()->get(Lettering::class)->letter($this->dossier, array_map(intval(...), $lines), 'test');
        self::assertSame(150000, $this->march()->unread);
        self::assertSame([], $this->doubts('2026-03-01'));
    }

    /** The payment of goods, and one of an invoice of the à-nouveaux: no VAT to move that the books could tell. */
    public function testAPaymentThatMovesNoVatSaysNothing(): void
    {
        $this->entry($this->dossier, 'VTE', '2026-02-12', 'FV-2', ['411000/C0019 D 1200.00', '701000 C 1000.00', '445710 C 200.00'], true);
        $this->receipt('1200.00');
        self::assertTrue($this->march()->isOk());
        $this->entry($this->dossier, 'AN', '2026-01-01', 'AN-2026', ['411000/C0019 D 2400.00', '110000 C 2400.00'], true);
        $this->entry($this->dossier, 'BQ', '2026-03-14', 'BQ-3', ['512000 D 2400.00', '411000/C0019 C 2400.00'], true);
        self::assertTrue($this->march()->isOk());
        self::assertSame([], $this->doubts('2026-03-01'), 'Aucune TVA en attente dans les à-nouveaux : rien à dire.');
    }

    /** VAT waited in the à-nouveaux, which name no customer: the receipt of an invoice of before is a doubt, its VAT moved it is none. */
    public function testAnInvoiceOfTheOpeningIsADoubt(): void
    {
        $this->customer('C0020', '411LEGN');
        $this->entry($this->dossier, 'AN', '2026-01-01', 'AN-2026', ['411000/C0020 D 2400.00', '445800 C 400.00', '110000 C 2000.00'], true);
        $receipt = $this->entry($this->dossier, 'BQ', '2026-03-14', 'BQ-3', ['512000 D 2400.00', '411000/C0020 C 2400.00'], true);
        self::assertTrue($this->march()->isOk(), 'Rien n’est sûr : la déclaration n’est pas refusée.');
        self::assertSame(['BQ-3' => VatDoubt::OpeningInvoice], $this->doubts('2026-03-01'));

        self::getContainer()->get(Ledger::class)->reverse($receipt, new \DateTimeImmutable('2026-03-15'), 'test');
        $this->entry($this->dossier, 'BQ', '2026-03-16', 'BQ-4', ['512000 D 2400.00', '411000/C0020 C 2400.00', '445800 D 400.00', '445710 C 400.00'], true);
        self::assertSame([[], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);
    }

    /** The customer is abroad: their invoice bore no VAT. */
    public function testAnInvoiceOfTheOpeningAbroadIsNoDoubt(): void
    {
        $this->customer('C0020', '411LEGN', 'CH');
        $this->entry($this->dossier, 'AN', '2026-01-01', 'AN-2026', ['411000/C0020 D 2400.00', '445800 C 400.00', '110000 C 2000.00'], true);
        $this->entry($this->dossier, 'BQ', '2026-03-14', 'BQ-3', ['512000 D 2400.00', '411000/C0020 C 2400.00'], true);
        self::assertSame([], $this->doubts('2026-03-01'));
    }

    /** The next exercise is open in the same dossier: its à-nouveaux stand for the invoice, whose VAT is known. */
    public function testTheOpeningOfTheNextExerciseStandsForTheInvoice(): void
    {
        self::getContainer()->get(Exercises::class)->open($this->dossier, '2027', new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-12-31'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->entry($this->dossier, 'AN', '2027-01-01', 'AN-2027', ['411000/C0019 D 3600.00', '445800 C 600.00', '110000 C 3000.00'], true);
        $this->entry($this->dossier, 'BQ', '2027-01-20', 'BQ-9', ['512000 D 3600.00', '411000/C0019 C 3600.00'], true);
        self::assertSame([300000, ['BQ-9'], false], [$this->turnover('2027-01-01')->unread, $this->turnover('2027-01-01')->documents, $this->turnover('2027-01-01')->isOk()]);
    }

    /** 500,00 moved instead of 600,00, the invoice paid whole: 100,00 of VAT, 500,00 of base, in no line. Then 700,00: too much. */
    public function testAnotherAmountThanTheInvoicesVatIsAGap(): void
    {
        $receipt = $this->entry($this->dossier, 'BQ', '2026-03-10', 'BQ-1', ['512000 D 3600.00', '411000/C0019 C 3600.00', '445800 D 500.00', '445710 C 500.00'], true);
        $check = $this->march();
        self::assertSame([300000, 50000, ['BQ-1'], false], [$check->accounting, $check->unread, $check->documents, $check->isOk()]);
        self::assertSame([], $this->doubts('2026-03-01'));

        self::getContainer()->get(Ledger::class)->reverse($receipt, new \DateTimeImmutable('2026-03-11'), 'test');
        $this->entry($this->dossier, 'BQ', '2026-03-12', 'BQ-2', ['512000 D 3600.00', '411000/C0019 C 3600.00', '445800 D 700.00', '445710 C 700.00'], true);
        self::assertSame([-50000, false], [$this->march()->unread, $this->march()->isOk()]);
    }

    /** Half of it paid, 200,00 moved instead of 300,00: a doubt, no refusal. A cent of rounding is none. */
    public function testAnotherAmountOnAPartIsADoubt(): void
    {
        $receipt = $this->entry($this->dossier, 'BQ', '2026-03-10', 'BQ-1', ['512000 D 1800.00', '411000/C0019 C 1800.00', '445800 D 200.00', '445710 C 200.00'], true);
        self::assertSame([['BQ-1' => VatDoubt::OtherVatMoved], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);

        self::getContainer()->get(Ledger::class)->reverse($receipt, new \DateTimeImmutable('2026-03-11'), 'test');
        $this->entry($this->dossier, 'BQ', '2026-03-12', 'BQ-2', ['512000 D 1800.00', '411000/C0019 C 1800.00', '445800 D 300.01', '445710 C 300.01'], true);
        self::assertSame([], $this->doubts('2026-03-01'));
    }

    /** A retention left owed on 411700 is not received: neither is its VAT. An advance taken off the invoice: no measure any more. */
    public function testWhatIsNotReceivedInMoneyIsNoDoubt(): void
    {
        $this->entry($this->dossier, 'BQ', '2026-03-10', 'BQ-1', ['512000 D 3420.00', '411700/C0019 D 180.00', '411000/C0019 C 3600.00', '445800 D 570.00', '445710 C 570.00'], true);
        self::assertSame([[], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);

        $this->customer('C0020', '411LEGN');
        $this->entry($this->dossier, 'VTE', '2026-03-02', 'FV-2', ['411000/C0020 D 2400.00', '706000 C 2000.00', '445800 C 400.00'], true);
        $this->entry($this->dossier, 'OD', '2026-03-02', 'FV-2', ['419100/C0020 D 500.00', '445800 D 100.00', '411000/C0020 C 600.00'], true);
        $this->entry($this->dossier, 'BQ', '2026-03-20', 'BQ-2', ['512000 D 1700.00', '411000/C0020 C 1700.00', '445800 D 300.00', '445710 C 300.00'], true);
        self::assertSame([], $this->doubts('2026-03-01'));
    }

    /** A direct debit rejected in March, its VAT left collected since February; then taken back as it should. */
    public function testARejectedReceiptIsADoubtUntilItsVatIsBack(): void
    {
        $this->entry($this->dossier, 'BQ', '2026-02-20', 'BQ-1', ['512000 D 3600.00', '411000/C0019 C 3600.00', '445800 D 600.00', '445710 C 600.00'], true);
        $this->entry($this->dossier, 'BQ', '2026-03-05', 'REJ-0', ['411000/C0019 D 1200.00', '512000 C 1200.00'], true);
        self::assertSame([], $this->doubts('2026-03-01'), 'Un autre montant : un remboursement, sans doute.');
        $rejected = $this->entry($this->dossier, 'BQ', '2026-03-10', 'REJ-1', ['411000/C0019 D 3600.00', '512000 C 3600.00'], true);
        self::assertSame([['REJ-1' => VatDoubt::RejectedReceipt], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);

        self::getContainer()->get(Ledger::class)->reverse($rejected, new \DateTimeImmutable('2026-03-11'), 'test');
        $this->entry($this->dossier, 'BQ', '2026-03-12', 'REJ-2', ['411000/C0019 D 3600.00', '512000 C 3600.00', '445710 D 600.00', '445800 C 600.00'], true);
        self::assertSame([[], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);
    }

    /** One service collected at once among services that wait; in a company that never waits, or on debits, nothing. */
    public function testAServiceCollectedWhenBilledIsADoubt(): void
    {
        $this->entry($this->dossier, 'VTE', '2026-02-11', 'FV-2', ['411000/C0019 D 1200.00', '706000 C 1000.00', '445800 C 200.00'], true);
        $this->entry($this->dossier, 'VTE', '2026-03-12', 'FV-3', ['411000/C0019 D 600.00', '706000 C 500.00', '445710 C 100.00'], true);
        $this->entry($this->dossier, 'VTE', '2026-03-13', 'FV-4', ['411000/C0019 D 600.00', '701000 C 500.00', '445710 C 100.00'], true);
        self::assertSame([['FV-3' => VatDoubt::CollectedWhenBilled], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);

        foreach (['FV-5', 'FV-6'] as $document) {
            $this->entry($this->dossier, 'VTE', '2026-03-14', $document, ['411000/C0019 D 600.00', '704000 C 500.00', '445710 C 100.00'], true);
        }
        self::assertSame([], $this->doubts('2026-03-01'), 'La plupart des prestations se taxent à la facture : la société le fait exprès.');
    }

    /** Two customers' cheques in one entry of the bank: each line is read on its own, the goods of one of them left out. */
    public function testARemittanceOfSeveralCustomers(): void
    {
        $this->customer('C0020', '411LEGN');
        $this->customer('C0021', '411TISS');
        $this->entry($this->dossier, 'VTE', '2026-02-11', 'FV-2', ['411000/C0020 D 1200.00', '706000 C 1000.00', '445800 C 200.00'], true);
        $this->entry($this->dossier, 'VTE', '2026-02-12', 'FV-3', ['411000/C0021 D 600.00', '701000 C 500.00', '445710 C 100.00'], true);
        $this->entry($this->dossier, 'BQ', '2026-03-10', 'REM-1', ['512000 D 5400.00', '411000/C0019 C 3600.00', '411000/C0020 C 1200.00', '411000/C0021 C 600.00'], true);
        self::assertSame([400000, ['REM-1'], false], [$this->march()->unread, $this->march()->documents, $this->march()->isOk()]);
    }

    /** One customer paying two invoices, a line for each. */
    public function testAReceiptOfTwoLinesOfOneCustomer(): void
    {
        $this->entry($this->dossier, 'VTE', '2026-02-11', 'FV-2', ['411000/C0019 D 1200.00', '706000 C 1000.00', '445800 C 200.00'], true);
        $this->entry($this->dossier, 'BQ', '2026-03-10', 'BQ-1', ['512000 D 4800.00', '411000/C0019 C 3600.00', '411000/C0019 C 1200.00'], true);
        self::assertSame([400000, ['BQ-1']], [$this->march()->unread, $this->march()->documents]);
    }

    /** The month's VAT moved by an entry of its own, without customer: the receipt left nothing behind. */
    public function testAVatMovedApartSaysNothing(): void
    {
        $receipt = $this->receipt('3600.00');
        self::assertSame([$receipt->getDocument()], $this->march()->documents);
        $this->entry($this->dossier, 'OD', '2026-03-31', 'OD-9', ['445800 D 600.00', '445710 C 600.00'], true);
        self::assertSame([[], []], [$this->march()->documents, $this->doubts('2026-03-01')]);
    }

    /** Moved apart for less than the receipts left: nobody is named, so it is a doubt, on that entry. */
    public function testAVatMovedApartThatDoesNotCoverTheReceiptsIsADoubt(): void
    {
        $this->receipt('3600.00');
        $this->entry($this->dossier, 'OD', '2026-03-31', 'OD-9', ['445800 D 450.00', '445710 C 450.00'], true);
        self::assertSame([['OD-9' => VatDoubt::MovedApart], true], [$this->doubts('2026-03-01'), $this->march()->isOk()]);
    }

    /** The company on debits: the invoice itself is the fault, in its own month. */
    public function testOnDebitsTheInvoiceIsTheFault(): void
    {
        $returns = self::getContainer()->get(VatReturns::class);
        self::assertTrue($this->turnover('2026-02-01')->isOk());
        $settings = $returns->settingsOf($this->dossier);
        $settings->describe($settings->getRegime(), true, $settings->getDeductionCoefficient());
        self::getContainer()->get('doctrine')->getManager()->persist($settings);
        self::getContainer()->get('doctrine')->getManager()->flush();
        self::assertSame([300000, ['FV-1']], [$this->turnover('2026-02-01')->unread, $this->turnover('2026-02-01')->documents]);
    }

    private function customer(string $code, string $auxiliary, string $country = 'FR'): void
    {
        $customer = new ThirdParty($this->dossier, $code, ThirdPartyKind::Customer, 'Client '.$code);
        $customer->locate(null, null, null, null, $country, null, null, null);
        $customer->keepOn(self::getContainer()->get(AccountRepository::class)->findOneByNumber($this->dossier, '411000') ?? throw new \LogicException('411000'), $auxiliary);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->persist($customer);
        $manager->flush();
    }

    private function receipt(string $amount): Entry
    {
        return $this->entry($this->dossier, 'BQ', '2026-03-10', 'BQ-1', ['512000 D '.$amount, '411000/C0019 C '.$amount], true);
    }

    /**
     * @phpstan-impure
     *
     * @return array<string, VatDoubt> by document
     */
    private function doubts(string $start): array
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $bench = $returns->workbench($this->dossier, $returns->period($this->dossier, new \DateTimeImmutable($start)) ?? throw new \LogicException($start));
        $doubts = [];
        foreach ($bench->entries as $entry) {
            if (null !== $entry->doubt) {
                $doubts[$entry->document] = $entry->doubt;
            }
        }

        return $doubts;
    }

    /** @phpstan-impure */
    private function march(): VatCheck
    {
        return $this->turnover('2026-03-01');
    }

    private function turnover(string $start): VatCheck
    {
        $returns = self::getContainer()->get(VatReturns::class);
        $bench = $returns->workbench($this->dossier, $returns->period($this->dossier, new \DateTimeImmutable($start)) ?? throw new \LogicException($start));

        return $bench->checks($bench->computation->values)[0];
    }
}
