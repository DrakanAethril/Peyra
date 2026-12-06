<?php

declare(strict_types=1);

namespace App\Service\Document\Generator;

/**
 * An invoice to generate as the teacher described it (step 2.1b), before InvoiceRules checks it:
 * texts as posted (dates in ISO, as Px:DateInput posts them), unit prices in cents
 * (Px:AmountInput), LINE_ROWS rows of lines, the mention left out and the faults ticked, and the
 * error of each field (`line.<i>.<field>` for a row). Read from the query string for the preview
 * and from the body for the generation: the same fields both ways (toParameters()).
 */
final class InvoiceOrder
{
    /** Rows of lines the generator offers. */
    public const int LINE_ROWS = 6;

    /** What is generated (review 2.12a): a DocumentType value among GENERATED, empty for a purchase invoice. */
    public string $kind = '';

    /** The supplier's code (« F0001 »). */
    public string $supplier = '';
    public string $number = '';
    public string $date = '';
    public string $dueDate = '';
    public string $orderReference = '';

    /** « facturx » for a Factur-X received through the platform (step 6.3f), empty for a PDF. */
    public string $format = '';

    /** An OperationCategory value (BT-23), empty for goods. */
    public string $category = '';

    /** The day goods were delivered (BT-72), when not the invoice's. */
    public string $deliveryDate = '';

    /** The carriage charged on the document (BG-21), in cents. */
    public ?int $shipping = null;

    /** @var list<array{designation: string, unit: string, quantity: string, price: ?int, discount: string, rate: string}> */
    public array $lines = [];

    /** An InvoiceMention's value, or empty: every mention printed. */
    public string $missingMention = '';

    /** @var list<string> InvoiceFault values */
    public array $faults = [];

    /** @var array<string, string> by field */
    public array $errors = [];

    public function __construct()
    {
        $this->lines = array_fill(0, self::LINE_ROWS, ['designation' => '', 'unit' => '', 'quantity' => '', 'price' => null, 'discount' => '', 'rate' => '']);
    }

    /** A blank order dated on the dossier's date. */
    public static function on(\DateTimeImmutable $date): self
    {
        $order = new self();
        $order->date = $date->format('Y-m-d');

        return $order;
    }

    /** @param array<array-key, mixed> $parameters a request's query or body */
    public static function fromParameters(array $parameters): self
    {
        $order = new self();
        foreach (['kind', 'supplier', 'number', 'date', 'dueDate', 'orderReference', 'missingMention', 'format', 'category', 'deliveryDate'] as $field) {
            $order->{$field} = self::text($parameters[$field] ?? null);
        }
        $order->shipping = self::cents($parameters['shipping'] ?? null);
        for ($i = 0; $i < self::LINE_ROWS; ++$i) {
            $order->lines[$i] = [
                'designation' => self::text($parameters['line_designation_'.$i] ?? null),
                'unit' => self::text($parameters['line_unit_'.$i] ?? null),
                'quantity' => self::text($parameters['line_quantity_'.$i] ?? null),
                'price' => self::cents($parameters['line_price_'.$i] ?? null),
                'discount' => self::text($parameters['line_discount_'.$i] ?? null),
                'rate' => self::text($parameters['line_rate_'.$i] ?? null),
            ];
        }
        $faults = $parameters['faults'] ?? [];
        foreach (\is_array($faults) ? $faults : [] as $fault) {
            if (\is_string($fault) && '' !== $fault && !\in_array($fault, $order->faults, true)) {
                $order->faults[] = $fault;
            }
        }

        return $order;
    }

    /**
     * The order as fields again, for the preview's address (no token in it: nothing here is secret).
     *
     * @return array<string, string|list<string>>
     */
    public function toParameters(): array
    {
        $parameters = [
            'kind' => $this->kind,
            'supplier' => $this->supplier,
            'number' => $this->number,
            'date' => $this->date,
            'dueDate' => $this->dueDate,
            'orderReference' => $this->orderReference,
            'missingMention' => $this->missingMention,
            'format' => $this->format,
            'category' => $this->category,
            'deliveryDate' => $this->deliveryDate,
            'shipping' => null === $this->shipping ? '' : (string) $this->shipping,
        ];
        foreach ($this->lines as $i => $line) {
            if (self::isBlank($line)) {
                continue;
            }
            $parameters['line_designation_'.$i] = $line['designation'];
            $parameters['line_unit_'.$i] = $line['unit'];
            $parameters['line_quantity_'.$i] = $line['quantity'];
            $parameters['line_price_'.$i] = null === $line['price'] ? '' : (string) $line['price'];
            $parameters['line_discount_'.$i] = $line['discount'];
            $parameters['line_rate_'.$i] = $line['rate'];
        }
        if ([] !== $this->faults) {
            $parameters['faults'] = $this->faults;
        }

        return array_filter($parameters, static fn (string|array $value): bool => '' !== $value);
    }

    /** @param array{designation: string, unit: string, quantity: string, price: ?int, discount: string, rate: string} $line */
    public static function isBlank(array $line): bool
    {
        return '' === $line['designation'] && '' === $line['unit'] && '' === $line['quantity'] && null === $line['price'] && '' === $line['discount'] && '' === $line['rate'];
    }

    public function isFacturX(): bool
    {
        return 'facturx' === $this->format;
    }

    public function hasFault(string $fault): bool
    {
        return \in_array($fault, $this->faults, true);
    }

    public function error(string $field): ?string
    {
        return $this->errors[$field] ?? null;
    }

    private static function cents(mixed $value): ?int
    {
        $text = self::text($value);

        return 1 === preg_match('/^-?\d{1,15}$/', $text) ? (int) $text : null;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
