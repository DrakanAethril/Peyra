<?php

declare(strict_types=1);

namespace App\Service\Document\Generator;

use App\Enum\Document\DocumentType;
use App\Enum\Document\InvoiceFault;
use App\Enum\Document\InvoiceMention;
use App\Enum\EInvoicing\OperationCategory;
use App\Service\Shared\Money;

/**
 * An invoice to generate once InvoiceRules accepted it (step 2.1b): the supplier by its code, the
 * invoice's number, date and due date (null: the supplier's payment terms decide), its order
 * reference, its lines, the mention left out and the faults asked for. Kept on the pièce it made
 * (Document::$generation), by code and never by id, so that a copy of the dossier reads it alike.
 *
 * Its nature (review 2.12a): a purchase invoice, a supplier's credit note - its reference is then
 * the invoice it credits -, or a till receipt (« ticket de caisse »: paid on the spot, no due date,
 * no order, no addressee).
 *
 * Step 6.3f: its format - a PDF, or a Factur-X received through the platform -, the category of the
 * operation (BT-23), the day of delivery (BT-72) and the carriage charged on the document (BG-21), at
 * the first line's rate.
 */
final readonly class InvoiceOperation
{
    /**
     * @param list<InvoiceLine>   $lines
     * @param list<InvoiceFault>  $faults
     */
    public function __construct(
        public string $supplier,
        public string $number,
        public \DateTimeImmutable $date,
        public ?\DateTimeImmutable $dueDate,
        public ?string $orderReference,
        public array $lines,
        public ?InvoiceMention $missingMention,
        public array $faults,
        public DocumentType $type = DocumentType::PurchaseInvoice,
        public bool $facturX = false,
        public OperationCategory $category = OperationCategory::Goods,
        public ?\DateTimeImmutable $deliveryDate = null,
        public ?Money $shipping = null,
    ) {
    }

    public function has(InvoiceFault $fault): bool
    {
        return \in_array($fault, $this->faults, true);
    }

    /**
     * What the pièce keeps of it.
     *
     * @return array{type: string, supplier: string, number: string, date: string, dueDate: ?string, orderReference: ?string, lines: list<array{designation: string, quantity: string, unitPrice: int, rate: string, unit?: string, discount?: string}>, missingMention: ?string, faults: list<string>, format?: string, category?: string, deliveryDate?: string, shipping?: int}
     */
    public function toArray(): array
    {
        $extra = [];
        if ($this->facturX) {
            $extra['format'] = 'facturx';
        }
        if (OperationCategory::Goods !== $this->category) {
            $extra['category'] = $this->category->value;
        }
        if (null !== $this->deliveryDate) {
            $extra['deliveryDate'] = $this->deliveryDate->format('Y-m-d');
        }
        if (null !== $this->shipping) {
            $extra['shipping'] = $this->shipping->cents;
        }

        return [
            'type' => $this->type->value,
            'supplier' => $this->supplier,
            'number' => $this->number,
            'date' => $this->date->format('Y-m-d'),
            'dueDate' => $this->dueDate?->format('Y-m-d'),
            'orderReference' => $this->orderReference,
            'lines' => array_map(static fn (InvoiceLine $line): array => $line->toArray(), $this->lines),
            'missingMention' => $this->missingMention?->value,
            'faults' => array_map(static fn (InvoiceFault $fault): string => $fault->value, $this->faults),
        ] + $extra;
    }
}
