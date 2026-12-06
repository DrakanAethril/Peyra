<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\EInvoiceDirection;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\Sales\SalesDocumentType;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The year template's life on the simulated platform (step 6.3k): the company enters the reform on 01/09/2026, every
 * sales invoice from then is an invoice of the sales module linked to the entry it always had, and September to
 * December went through the platform as `fixtures/demo/einvoicing.yaml` says - facts written by hand from it.
 */
final class DemoEInvoicingTest extends KernelTestCase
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

    public function testTheCompanyEntersTheReformByAnticipationAndTheDateIsBackOnTheYearsEnd(): void
    {
        $this->within(function (): void {
            $settings = $this->entityManager()->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $this->dossier]) ?? throw new \LogicException('Settings.');
            self::assertSame('2026-09-01', $settings->getIssuingFrom()?->format('Y-m-d'));
            self::assertSame('2026-09-01', $settings->getEReportingFrom()?->format('Y-m-d'));
        });
        self::assertSame('2026-12-31', $this->dossier->getDossierDate()->format('Y-m-d'));
    }

    public function testEverySalesInvoiceOfTheEntriesIsAdoptedWithItsOwnAmountsAndEntry(): void
    {
        $this->within(function (): void {
            $invoices = array_values(array_filter(
                $this->entityManager()->getRepository(SalesDocument::class)->findBy(['dossier' => $this->dossier, 'type' => SalesDocumentType::Invoice]),
                static fn (SalesDocument $document): bool => $document->getDate()->format('Y-m-d') >= '2026-09-01',
            ));
            // FV-2026-0124 to FV-2026-0186 of year_2026.yaml.
            self::assertCount(63, $invoices);
            $byNumber = [];
            foreach ($invoices as $invoice) {
                $byNumber[(string) $invoice->getNumber()] = $invoice;
                $entry = $invoice->getEntry() ?? throw new \LogicException($invoice->getNumber().' has no entry.');
                self::assertSame($invoice->getNumber(), $entry->getDocument());
                self::assertFalse($invoice->isVatOnReceipts());
            }
            // The entry's receivable is the invoice's total including tax: 11 514,00 = 9 595,00 + 1 919,00.
            self::assertSame(1_151_400, $byNumber['FV-2026-0124']->getTotals()->includingTax->cents);
            // Chalets Muller, in Switzerland: no VAT, goods.
            self::assertSame(1_135_000, $byNumber['FV-2026-0140']->getTotals()->includingTax->cents);
            self::assertSame('goods', $byNumber['FV-2026-0140']->getOperationCategory()?->value);
            // Hélène Morin's 10 % on the labour of the 20/11.
            self::assertSame(539_000, $byNumber['FV-2026-0168']->getTotals()->includingTax->cents);
            self::assertSame('services', $byNumber['FV-2026-0168']->getOperationCategory()?->value);
        });
    }

    public function testTheProfessionalsInvoicesAreDepositedAndAnsweredByTheirDay(): void
    {
        $this->within(function (): void {
            $platform = self::getContainer()->get(EInvoicePlatform::class);
            $codes = function (string $number) use ($platform): array {
                $einvoice = $platform->issued($this->dossier, $number) ?? throw new \LogicException($number.' is not on the platform.');

                return array_map(static fn (EInvoiceStatus $status): int => $status->getCode()->value, $platform->statusesOf($einvoice));
            };
            self::assertSame([200, 201, 202, 203, 204, 205], $codes('FV-2026-0124'));
            $answer = $platform->statusesOf($platform->issued($this->dossier, 'FV-2026-0124') ?? throw new \LogicException('0124'))[4];
            self::assertSame('2026-09-02', $answer->getPostedOn()->format('Y-m-d'));
            self::assertSame(StatusEmitter::Buyer, $answer->getEmitter());
            self::assertNull($answer->getPostedBy());
            // Past 20/11 only the taking charge; past 10/12 nothing but the platform's four.
            self::assertSame([200, 201, 202, 203, 204], $codes('FV-2026-0169'));
            self::assertSame([200, 201, 202, 203], $codes('FV-2026-0179'));
            // Agencements Rivoire disputes, the Boulangerie Thevenon refuses a wrong rate.
            self::assertSame([200, 201, 202, 203, 204, 207], $codes('FV-2026-0141'));
            self::assertSame([200, 201, 202, 203, 204, 210], $codes('FV-2026-0154'));
            $refused = $platform->issued($this->dossier, 'FV-2026-0154') ?? throw new \LogicException('0154');
            self::assertSame('TX_TVA_ERR', $platform->latestOf($refused)?->getReasonCode());
            self::assertTrue($platform->awaitsCancellation($refused), 'Son avoir interne reste à établir : il bougerait les livres.');
            self::assertSame('2026-10-22', $platform->statusesOf($refused)[5]->getPostedOn()->format('Y-m-d'));
        });
    }

    public function testWhatIsLeftToDepositAndWhatNeverGoesThroughThePlatform(): void
    {
        $this->within(function (): void {
            $deposited = array_map(static fn (EInvoice $einvoice): string => $einvoice->getNumber(), $this->entityManager()->getRepository(EInvoice::class)->findBy(['dossier' => $this->dossier, 'direction' => EInvoiceDirection::Issued]));
            // The five professionals' invoices of 15 to 22/12 wait for the mission; the private customers and Switzerland never go there.
            foreach (['FV-2026-0181', 'FV-2026-0182', 'FV-2026-0183', 'FV-2026-0185', 'FV-2026-0186', 'FV-2026-0127', 'FV-2026-0140', 'FV-2026-0184'] as $number) {
                self::assertNotContains($number, $deposited);
            }
            self::assertCount(46, $deposited);
        });
    }

    public function testTheEReportingOfSeptemberToNovemberIsTransmittedAndDecemberWaits(): void
    {
        $this->within(function (): void {
            /** @var list<EReportingFiling> $filings */
            $filings = $this->entityManager()->getRepository(EReportingFiling::class)->findBy(['dossier' => $this->dossier], ['id' => 'ASC']);
            self::assertCount(8, $filings);
            foreach ($filings as $filing) {
                self::assertSame(EReportingKind::Transactions, $filing->getKind());
                self::assertTrue($filing->isDeposited());
                self::assertLessThanOrEqual('2026-11-30', $filing->getPeriodEnd()->format('Y-m-d'));
            }
            $late = array_values(array_filter($filings, static fn (EReportingFiling $filing): bool => $filing->getFiledOn() > $filing->getDueOn()));
            self::assertCount(1, $late);
            self::assertSame('2026-10-11', $late[0]->getPeriodStart()->format('Y-m-d'));
            self::assertSame('2026-11-05', $late[0]->getFiledOn()->format('Y-m-d'));

            // The first decade: Chalets Muller by its invoice, with its identifier and its category; Hartmann's purchase.
            $first = $filings[0]->getContent();
            self::assertSame('2026-09-01', $filings[0]->getPeriodStart()->format('Y-m-d'));
            $numbers = array_map(static fn ($line): string => $line->number, $first->international);
            self::assertContains('FV-2026-0140', $numbers);
            foreach ($first->international as $line) {
                self::assertNotNull($line->partyId);
                self::assertNotNull($line->category);
            }
            // Girard's invoice of the 04/09 is the private customers' line of the day: 1 620,00 at 10 %.
            $b2c = array_values(array_filter($first->b2c, static fn ($line): bool => '2026-09-04' === $line->day->format('Y-m-d')));
            self::assertSame(162_000, $b2c[0]->base->cents);
        });
    }

    public function testTheFacturXInvoicesOfNovemberAreKeptOnTheirPieces(): void
    {
        $this->within(function (): void {
            $pieces = $this->entityManager()->createQueryBuilder()->select('d')->from(Document::class, 'd')
                ->where('d.dossier = :dossier')->andWhere('d.number IN (:numbers)')->setParameter('dossier', $this->dossier)
                ->setParameter('numbers', ['FA-2611-0457', 'PRL-26-02874', 'FM-2026-0911'])->getQuery()->getResult();
            self::assertCount(3, $pieces);
            foreach ($pieces as $piece) {
                self::assertNotNull($piece->getEinvoiceXml());
                self::assertNotNull($piece->getEntry(), 'Posted to the entry of the year.');
                if ('FA-2611-0457' !== $piece->getNumber()) {
                    continue;
                }
                // The reference XML's invoice (review 6.3l): the 5 % on its line, the port a charge of the document,
                // the order and the delivery - never a line of negative price (BR-27).
                $invoice = CiiInvoiceReader::read((string) $piece->getEinvoiceXml());
                self::assertCount(1, $invoice->lines);
                self::assertSame(['MTQ', 13_800, 262_200], [$invoice->lines[0]->unitCode, $invoice->lines[0]->allowances[0]->amount->cents, $invoice->lines[0]->total->cents]);
                self::assertSame([8_500, 270_700, 54_140, 324_840], [$invoice->totals->chargeTotal?->cents, $invoice->totals->taxBasisTotal?->cents, $invoice->totals->taxTotal?->cents, $invoice->totals->grandTotal?->cents]);
                self::assertSame(['CF-0098', '2026-11-10'], [$invoice->buyerOrderReference, $invoice->deliveryDate?->format('Y-m-d')]);
            }
        });
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function within(callable $work): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, $work);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($this->dossier);
    }
}
