<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The codes of the norm the CII XML of an invoice uses (step 6.3b), versioned data
 * (`config/einvoicing/cii.yaml`, with its sources and `verified` marks): the profile, the type codes,
 * the billing frames, the VAT categories and the exemptions Peyra writes, the payment means by
 * payment method, the subjects of the notes, the units (UN/ECE Rec. 20).
 *
 * Read once and checked whole - a missing or malformed key names its place and nothing is served.
 * The file never changes while the application runs, so it is kept for the life of the worker.
 *
 * @phpstan-type Exemption array{code: string, reason: string}
 */
final class CiiCodes
{
    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/einvoicing/cii.yaml')]
        private readonly string $file,
    ) {
    }

    /** BT-24: « urn:cen.eu:en16931:2017 ». */
    public function profile(): string
    {
        return $this->text(['profile']);
    }

    /** BT-5: « EUR ». */
    public function currency(): string
    {
        return $this->text(['currency']);
    }

    /** BT-3 of an invoicing document: 380, 381 or 386. */
    public function invoiceType(SalesDocumentType $type): string
    {
        return match ($type) {
            SalesDocumentType::Invoice => $this->text(['invoice_types', 'invoice']),
            SalesDocumentType::CreditNote => $this->text(['invoice_types', 'credit_note']),
            SalesDocumentType::Deposit => $this->text(['invoice_types', 'deposit']),
            default => throw new \LogicException('Only an invoicing document has an e-invoice.'),
        };
    }

    /** @return list<string> the billing frames (BT-23) Peyra writes */
    public function billingFrames(): array
    {
        return $this->texts(['billing_frames', 'codes']);
    }

    /** @return list<string> the VAT categories a platform admits (G2.31) */
    public function admittedCategories(): array
    {
        return $this->texts(['vat_categories', 'admitted']);
    }

    /** @return Exemption|null the exemption Peyra writes for a category without VAT (K, G, AE) */
    public function exemption(string $category): ?array
    {
        $this->load();
        $exemptions = $this->node(['vat_categories', 'exemptions']);
        if (!\is_array($exemptions) || !isset($exemptions[$category])) {
            return null;
        }

        return ['code' => $this->text(['vat_categories', 'exemptions', $category, 'code']), 'reason' => $this->text(['vat_categories', 'exemptions', $category, 'reason'])];
    }

    /** BT-81 of a payment method. */
    public function paymentMeans(PaymentMethod $method): string
    {
        return $this->text(['payment_means', $method->value]);
    }

    /** BT-21 of a note: `legal`, `late_penalties`, `recovery_fee` or `cash_discount`. */
    public function noteSubject(string $note): string
    {
        return $this->text(['note_subjects', $note]);
    }

    /** @return array{code: string, reason: string} BT-140 and BT-139 of a line's discount */
    public function lineDiscount(): array
    {
        return ['code' => $this->text(['line_discount', 'code']), 'reason' => $this->text(['line_discount', 'reason'])];
    }

    /** @return array{code: string, reason: string} BT-105 and BT-104 of the carriage a supplier charges on the document (step 6.3f) */
    public function shippingCharge(): array
    {
        return ['code' => $this->text(['shipping_charge', 'code']), 'reason' => $this->text(['shipping_charge', 'reason'])];
    }

    /** BT-97 of the cash discount, a document allowance. */
    public function cashDiscountReason(): string
    {
        return $this->text(['cash_discount_reason']);
    }

    /** @return list<string> the units the table knows, in its order (the generator's list) */
    public function units(): array
    {
        $this->load();
        $codes = $this->node(['units', 'codes']);

        return \is_array($codes) ? array_map(strval(...), array_keys($codes)) : [];
    }

    /** BT-130 of a unit of Peyra (« pièce » → H87), C62 when the table does not know it. */
    public function unit(string $unit): string
    {
        $this->load();
        $codes = $this->node(['units', 'codes']);
        $key = mb_strtolower(trim($unit));
        if (\is_array($codes) && \is_string($codes[$key] ?? null)) {
            return $codes[$key];
        }

        return $this->text(['units', 'default']);
    }

    /** Reads and checks the whole file: every key a method reads is present and of its kind. */
    public function check(): void
    {
        $this->load();
    }

    private function load(): void
    {
        if (null !== $this->data) {
            return;
        }
        $data = Yaml::parseFile($this->file);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException($this->file.' : un dictionnaire est attendu.');
        }
        /* @var array<string, mixed> $data */
        $this->data = $data;
        try {
            foreach ([['profile'], ['currency'], ['invoice_types', 'invoice'], ['invoice_types', 'credit_note'], ['invoice_types', 'deposit'], ['line_discount', 'code'], ['line_discount', 'reason'], ['shipping_charge', 'code'], ['shipping_charge', 'reason'], ['cash_discount_reason'], ['units', 'default']] as $path) {
                $this->text($path);
            }
            foreach (PaymentMethod::cases() as $method) {
                $this->text(['payment_means', $method->value]);
            }
            foreach (['legal', 'late_penalties', 'recovery_fee', 'cash_discount'] as $note) {
                $this->text(['note_subjects', $note]);
            }
            $this->texts(['billing_frames', 'codes']);
            $admitted = $this->texts(['vat_categories', 'admitted']);
            $exemptions = $this->node(['vat_categories', 'exemptions']);
            if (!\is_array($exemptions)) {
                throw new \UnexpectedValueException($this->file.' : vat_categories.exemptions est un dictionnaire.');
            }
            foreach (array_keys($exemptions) as $category) {
                if (!\in_array($category, $admitted, true)) {
                    throw new \UnexpectedValueException(\sprintf('%s : vat_categories.exemptions.%s n’est pas une catégorie admise.', $this->file, $category));
                }
                $this->text(['vat_categories', 'exemptions', (string) $category, 'code']);
                $this->text(['vat_categories', 'exemptions', (string) $category, 'reason']);
            }
            $codes = $this->node(['units', 'codes']);
            if (!\is_array($codes) || [] === $codes) {
                throw new \UnexpectedValueException($this->file.' : units.codes est un dictionnaire.');
            }
            foreach ($codes as $unit => $code) {
                if (!\is_string($code) || 1 !== preg_match('/^[A-Z0-9]{2,3}$/', $code) || mb_strtolower((string) $unit) !== (string) $unit) {
                    throw new \UnexpectedValueException(\sprintf('%s : units.codes.%s : une unité en minuscules et un code de deux ou trois caractères.', $this->file, $unit));
                }
            }
        } catch (\UnexpectedValueException $fault) {
            $this->data = null;
            throw $fault;
        }
    }

    /** @param list<string> $path */
    private function node(array $path): mixed
    {
        $node = $this->data;
        foreach ($path as $key) {
            if (!\is_array($node) || !\array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return $node;
    }

    /** @param list<string> $path */
    private function text(array $path): string
    {
        $this->load();
        $value = $this->node($path);
        if (!\is_string($value) || '' === $value) {
            throw new \UnexpectedValueException(\sprintf('%s : %s est un texte.', $this->file, implode('.', $path)));
        }

        return $value;
    }

    /**
     * @param list<string> $path
     *
     * @return list<string>
     */
    private function texts(array $path): array
    {
        $this->load();
        $value = $this->node($path);
        if (!\is_array($value) || [] === $value || !array_is_list($value)) {
            throw new \UnexpectedValueException(\sprintf('%s : %s est une liste de textes.', $this->file, implode('.', $path)));
        }
        $texts = [];
        foreach ($value as $item) {
            if (!\is_string($item) || '' === $item) {
                throw new \UnexpectedValueException(\sprintf('%s : %s est une liste de textes.', $this->file, implode('.', $path)));
            }
            $texts[] = $item;
        }

        return $texts;
    }
}
