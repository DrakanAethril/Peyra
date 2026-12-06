<?php

declare(strict_types=1);

namespace App\Tests\Service\Sales;

use App\Entity\Dossier\Dossier;
use App\Entity\Inventory\Article;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\EInvoicing\OperationCategory;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Inventory\ArticleRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\Sales\SalesSequenceRepository;
use App\Repository\Tax\VatSettingsRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\AuditTrail;
use App\Service\Inventory\Stock\StockMovements;
use App\Service\Purchasing\Receipts;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesPosting;
use App\Service\Shared\Money;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The new mentions of a commercial document (step 6.3a), in BuildsLedger's dossier: the category its
 * articles propose, the one chosen, frozen at validation and carried from the order to the invoice
 * with the delivery address; a missing SIREN or category blocks at G and B and only warns at A.
 */
final class SalesMentionsTest extends KernelTestCase
{
    use BuildsLedger;

    public function testTheCategoryIsProposedChosenFrozenAndCarried(): void
    {
        $dossier = $this->withArticles($this->ledgerDossier());
        $documents = self::getContainer()->get(SalesDocuments::class);
        $this->customer($dossier)->identify('552100554', null);

        $order = $this->draft($documents, $dossier, SalesDocumentType::Order, ['PF001', 'POSE'], '', ['street' => '12 rue des Chênes', 'postalCode' => '42600', 'city' => 'Montbrison']);
        self::assertNull($order->getOperationCategory());
        self::assertSame(OperationCategory::Both, $documents->category($order));
        self::assertSame(['12 rue des Chênes', '42600 Montbrison'], $documents->deliveryToPrint($order)?->printLines());

        $documents->validate($order, 'test');
        self::assertSame(OperationCategory::Both, $order->getOperationCategory());

        $delivery = $documents->transform($order, SalesDocumentType::Delivery, 'test');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame(OperationCategory::Both, $delivery->getOperationCategory());
        $documents->validate($delivery, 'test');
        $invoice = $documents->transform($delivery, SalesDocumentType::Invoice, 'test');
        self::assertSame(OperationCategory::Both, $invoice->getOperationCategory());
        self::assertSame('Montbrison', $invoice->getDeliveryAddress()?->city);

        $goods = $this->draft($documents, $dossier, SalesDocumentType::Invoice, ['PF001', 'PORT'], 'services');
        self::assertSame(OperationCategory::Goods, $documents->proposedCategory($goods));
        self::assertSame(OperationCategory::Services, $documents->category($goods));
    }

    public function testAMissingMentionBlocksAtGAndBAndWarnsAtA(): void
    {
        $dossier = $this->withArticles($this->ledgerDossier());
        $warning = self::getContainer()->get(SalesDocuments::class);
        $blocking = $this->documentsAt(AssistanceLevel::Blocking);

        $invoice = $this->draft($warning, $dossier, SalesDocumentType::Invoice, ['PORT'], '');
        self::assertCount(2, $warning->validationWarnings($invoice));
        self::assertSame([], $warning->validationRefusals($invoice));
        $refusals = $blocking->validationRefusals($invoice);
        self::assertCount(2, $refusals);
        self::assertStringContainsString('SIREN du client Girard, Jean et Anne', $refusals[0]);
        self::assertSame([], $this->documentsAt(AssistanceLevel::None)->validationWarnings($invoice));

        $this->customer($dossier)->identify('552100554', null);
        $quote = $this->draft($blocking, $dossier, SalesDocumentType::Quote, ['PORT'], '');
        self::assertSame([], $blocking->validationRefusals($quote));
        $complete = $this->draft($blocking, $dossier, SalesDocumentType::Invoice, ['PORT'], 'goods');
        self::assertSame([], $blocking->validationRefusals($complete));

        $this->customer($dossier)->describe('C0019', $this->customer($dossier)->getKind(), 'Girard, Jean et Anne', true);
        $this->customer($dossier)->identify(null, null);
        self::assertSame([], $blocking->validationRefusals($invoice));
    }

    private function withArticles(Dossier $dossier): Dossier
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([['PF001', 'Fenêtre chêne', 'pièce', '701000'], ['POSE', 'Pose', 'heure', '706000'], ['PORT', 'Port', 'forfait', '708500']] as [$code, $designation, $unit, $account]) {
            $article = new Article($dossier, $code);
            $article->describe($code, $designation, $unit, Money::cents(10_000), '20', $account, false);
            $entityManager->persist($article);
        }
        $entityManager->flush();

        return $dossier;
    }

    private function customer(Dossier $dossier): ThirdParty
    {
        return self::getContainer()->get(ThirdPartyRepository::class)->findOneBy(['dossier' => $dossier, 'code' => 'C0019']) ?? throw new \LogicException('C0019');
    }

    /**
     * @param list<string>          $articles
     * @param array<string, string> $delivery
     */
    private function draft(SalesDocuments $documents, Dossier $dossier, SalesDocumentType $type, array $articles, string $category, array $delivery = []): SalesDocument
    {
        $draft = new SalesDocumentDraft();
        $draft->customer = 'C0019';
        $draft->date = '2026-03-12';
        $draft->operationCategory = $category;
        $draft->deliveryStreet = $delivery['street'] ?? '';
        $draft->deliveryPostalCode = $delivery['postalCode'] ?? '';
        $draft->deliveryCity = $delivery['city'] ?? '';
        $draft->readLines(array_map(static fn (string $code): array => ['article' => $code, 'designation' => $code, 'unit' => 'pièce', 'quantity' => '1', 'unitPrice' => '100,00', 'discount' => '', 'rate' => '20'], $articles));
        $fields = $documents->check($draft, $dossier, $type) ?? throw new \LogicException(implode(' ', $draft->errors));
        $document = $documents->create($dossier, $type, $fields, 'test');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $document;
    }

    private function documentsAt(AssistanceLevel $level): SalesDocuments
    {
        $container = self::getContainer();

        return new SalesDocuments(
            $container->get(EntityManagerInterface::class),
            $container->get(SalesDocumentRepository::class),
            $container->get(SalesSequenceRepository::class),
            $container->get(ThirdPartyRepository::class),
            $container->get(ArticleRepository::class),
            $container->get(AuditTrail::class),
            $container->get(RegulatoryReader::class),
            $container->get(SalesPosting::class),
            $container->get(Receipts::class),
            $container->get(StockMovements::class),
            new readonly class($level) implements AssistanceLevels {
                public function __construct(private AssistanceLevel $level)
                {
                }

                public function for(Dossier $dossier): AssistanceLevel
                {
                    return $this->level;
                }
            },
            $container->get(VatSettingsRepository::class),
        );
    }
}
