<?php

declare(strict_types=1);

namespace App\Entity\EInvoicing;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Dossier\DossierOwnedTrait;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Entity\Shared\AppendOnly;
use App\Entity\Shared\DossierFileKey;
use App\Enum\EInvoicing\EInvoiceDirection;
use App\Repository\EInvoicing\EInvoiceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An electronic invoice as the simulated platform holds it (lot 6, step 6.3d): issued by the dossier's
 * company - the validated sales document it carries - or received by it (the pièce, step 6.3f); its
 * number, issue date, seller's and buyer's SIRENs as the XML says them; the XML itself and the key of
 * its Factur-X; the flow's number (« FX-2026-000001 », by dossier and year of the deposit); the
 * dossier's date it was deposited on and who deposited it.
 *
 * What is deposited is frozen: never changed nor deleted (AppendOnly). Its life is its statuses
 * (EInvoiceStatus). One per seller, number and year in a dossier (the rule DOUBLON).
 * EInvoicePlatform is the only writer.
 */
#[ORM\Entity(repositoryClass: EInvoiceRepository::class)]
#[ORM\Table(name: 'einvoice')]
#[ORM\UniqueConstraint(name: 'uniq_einvoice_invoice', columns: ['dossier_id', 'seller_siren', 'number', 'issue_year'])]
#[ORM\UniqueConstraint(name: 'uniq_einvoice_flow', columns: ['dossier_id', 'flow_number'])]
#[ORM\UniqueConstraint(name: 'uniq_einvoice_sales_document', columns: ['sales_document_id'])]
#[ORM\UniqueConstraint(name: 'uniq_einvoice_document', columns: ['document_id'])]
class EInvoice implements DossierOwned, AppendOnly
{
    use DossierOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 8, enumType: EInvoiceDirection::class)]
    private EInvoiceDirection $direction;

    /** The validated invoice, credit note or deposit invoice an issued one carries. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?SalesDocument $salesDocument = null;

    /** The pièce a received one arrived as (step 6.3f). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Document $document = null;

    /** The invoice's number (BT-1), « FV-2026-0257 ». */
    #[ORM\Column(length: 35)]
    private string $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $issueDate;

    /** The year of the issue date: the rule DOUBLON reads seller, number and year. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $issueYear;

    /** BT-30; empty when the XML carries none (a rejected deposit). */
    #[ORM\Column(length: 9)]
    private string $sellerSiren;

    /** BT-47; null when the XML carries none. */
    #[ORM\Column(length: 9, nullable: true)]
    private ?string $buyerSiren;

    /** The CII XML (profile EN 16931), as deposited. */
    #[ORM\Column(type: Types::TEXT)]
    private string $xml;

    /** `dossiers/12/einvoices/<random>.pdf`: the Factur-X, the PDF/A-3 carrying the XML. */
    #[ORM\Column(length: 255)]
    #[DossierFileKey]
    private string $pdfKey;

    /** « FX-2026-000001 ». */
    #[ORM\Column(length: 16)]
    private string $flowNumber;

    /** The dossier's date of the deposit. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $depositedOn;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $depositedBy;

    /**
     * The real time of the deposit (step 6.3e): a mission's programmed customers' answers reach the invoices
     * deposited after it was given, never those its template already held.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $depositedAt;

    private function __construct(Dossier $dossier, EInvoiceDirection $direction, string $number, \DateTimeImmutable $issueDate, string $sellerSiren, ?string $buyerSiren, string $xml, string $pdfKey, string $flowNumber, \DateTimeImmutable $depositedOn, ?User $depositedBy, \DateTimeImmutable $depositedAt)
    {
        $this->dossier = $dossier;
        $this->direction = $direction;
        $this->number = $number;
        $this->issueDate = $issueDate;
        $this->issueYear = (int) $issueDate->format('Y');
        $this->sellerSiren = $sellerSiren;
        $this->buyerSiren = $buyerSiren;
        $this->xml = $xml;
        $this->pdfKey = $pdfKey;
        $this->flowNumber = $flowNumber;
        $this->depositedOn = $depositedOn;
        $this->depositedBy = $depositedBy;
        $this->depositedAt = $depositedAt;
    }

    public static function issued(SalesDocument $document, string $number, \DateTimeImmutable $issueDate, string $sellerSiren, ?string $buyerSiren, string $xml, string $pdfKey, string $flowNumber, \DateTimeImmutable $depositedOn, ?User $depositedBy, \DateTimeImmutable $depositedAt): self
    {
        $invoice = new self($document->getDossier(), EInvoiceDirection::Issued, $number, $issueDate, $sellerSiren, $buyerSiren, $xml, $pdfKey, $flowNumber, $depositedOn, $depositedBy, $depositedAt);
        $invoice->salesDocument = $document;

        return $invoice;
    }

    /**
     * A supplier's invoice the platform made available to the dossier (step 6.3f): the pièce it arrived as,
     * its XML and its Factur-X - the pièce's own file -, received on the pièce's day of arrival.
     */
    public static function received(Document $document, string $number, \DateTimeImmutable $issueDate, string $sellerSiren, ?string $buyerSiren, string $xml, string $flowNumber, \DateTimeImmutable $receivedOn, \DateTimeImmutable $at): self
    {
        $invoice = new self($document->getDossier(), EInvoiceDirection::Received, $number, $issueDate, $sellerSiren, $buyerSiren, $xml, $document->getFileKey(), $flowNumber, $receivedOn, null, $at);
        $invoice->document = $document;

        return $invoice;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDirection(): EInvoiceDirection
    {
        return $this->direction;
    }

    public function getSalesDocument(): ?SalesDocument
    {
        return $this->salesDocument;
    }

    public function getDocument(): ?Document
    {
        return $this->document;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getIssueDate(): \DateTimeImmutable
    {
        return $this->issueDate;
    }

    public function getSellerSiren(): string
    {
        return $this->sellerSiren;
    }

    public function getBuyerSiren(): ?string
    {
        return $this->buyerSiren;
    }

    public function getXml(): string
    {
        return $this->xml;
    }

    public function getPdfKey(): string
    {
        return $this->pdfKey;
    }

    public function getFlowNumber(): string
    {
        return $this->flowNumber;
    }

    public function getDepositedOn(): \DateTimeImmutable
    {
        return $this->depositedOn;
    }

    public function getDepositedBy(): ?User
    {
        return $this->depositedBy;
    }

    public function getDepositedAt(): \DateTimeImmutable
    {
        return $this->depositedAt;
    }
}
