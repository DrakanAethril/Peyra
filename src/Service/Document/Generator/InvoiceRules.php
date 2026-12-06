<?php

declare(strict_types=1);

namespace App\Service\Document\Generator;

use App\Enum\Document\DocumentType;
use App\Enum\Document\InvoiceFault;
use App\Enum\Document\InvoiceMention;
use App\Enum\EInvoicing\OperationCategory;
use App\Service\Accounting\Template\VatRate;
use App\Service\Shared\DateValue;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * The one reading of an invoice to generate (step 2.1b, pure): a supplier of the dossier, a
 * number, a date, a due date that does not precede it, at least one line - each with its
 * designation, a positive quantity of three decimals at most, a price and a VAT rate - and a total
 * excluding tax above zero. The mention left out must be one of InvoiceMention; an unknown fault
 * is dropped (only a forged request sends one).
 *
 * Review 2.12a: the same reading for a supplier's credit note (its reference is the invoice it
 * credits) and a till receipt - paid on the spot, so neither a due date, nor an order, nor an
 * addressee (no « mauvais destinataire »), nor the mentions of an invoice's terms to leave out.
 *
 * Step 6.3f: a line's unit and discount percentage, the carriage, the day of delivery, the category of
 * the operation, and the format. A Factur-X is an invoice or a credit note whose lines all carry VAT
 * and which the platform would not reject: neither a doublon, nor its number, the supplier's SIREN or
 * VAT number left out. « Prix différent de la commande » asks for an invoice with its order;
 * « facture d'une autre société » is a Factur-X's, never with « mauvais destinataire ».
 */
final class InvoiceRules
{
    private const int TEXT = 40;
    private const int DESIGNATION = 120;
    private const int UNIT = 20;

    /** The mentions a Factur-X cannot leave out: the platform would reject it (BT-1, BT-30, BT-31). */
    private const array FACTURX_MENTIONS = [InvoiceMention::Number, InvoiceMention::SupplierSiren, InvoiceMention::SupplierVatNumber];

    /** What the generator makes. */
    public const array GENERATED = [DocumentType::PurchaseInvoice, DocumentType::CreditNote, DocumentType::Receipt];

    /**
     * The operation, or null with the order's errors set by field.
     *
     * @param callable(string): bool $isSupplier whether this code is a supplier of the dossier
     */
    public static function check(InvoiceOrder $order, callable $isSupplier): ?InvoiceOperation
    {
        $errors = [];
        $type = '' === $order->kind ? DocumentType::PurchaseInvoice : DocumentType::tryFrom($order->kind);
        if (!\in_array($type, self::GENERATED, true)) {
            $errors['kind'] = 'Choisissez une facture, un avoir ou un ticket.';
            $type = DocumentType::PurchaseInvoice;
        }
        $receipt = DocumentType::Receipt === $type;
        $facturX = 'facturx' === $order->format;
        if ('' !== $order->format && !$facturX) {
            $errors['format'] = 'Choisissez PDF ou Factur-X.';
        } elseif ($facturX && $receipt) {
            $errors['format'] = 'Un ticket de caisse ne passe pas par la plateforme : choisissez PDF.';
        }
        $category = '' === $order->category ? OperationCategory::Goods : OperationCategory::tryFrom($order->category);
        if (null === $category) {
            $errors['category'] = 'Choisissez la nature de l’opération dans la liste.';
            $category = OperationCategory::Goods;
        }
        $what = match ($type) {
            DocumentType::CreditNote => 'de l’avoir',
            DocumentType::Receipt => 'du ticket',
            default => 'de la facture',
        };

        if ('' === $order->supplier) {
            $errors['supplier'] = 'Choisissez le fournisseur.';
        } elseif (!$isSupplier($order->supplier)) {
            $errors['supplier'] = 'Ce fournisseur n’est pas un tiers du dossier.';
        }

        if ('' === $order->number) {
            $errors['number'] = 'Indiquez le numéro '.$what.'.';
        } elseif (mb_strlen($order->number) > self::TEXT) {
            $errors['number'] = \sprintf('Le numéro tient en %d caractères au plus.', self::TEXT);
        }
        if (mb_strlen($order->orderReference) > self::TEXT) {
            $errors['orderReference'] = \sprintf('La référence tient en %d caractères au plus.', self::TEXT);
        } elseif ($receipt && '' !== $order->orderReference) {
            $errors['orderReference'] = 'Un ticket de caisse ne porte pas de référence de commande.';
        } elseif (DocumentType::CreditNote === $type && '' === $order->orderReference) {
            $errors['orderReference'] = 'Indiquez le numéro de la facture que l’avoir annule ou réduit.';
        }

        $date = '' === $order->date ? null : DateValue::parse($order->date);
        if (null === $date) {
            $errors['date'] = '' === $order->date ? 'Indiquez la date '.$what.'.' : 'Une date au format JJ/MM/AAAA.';
        }
        $dueDate = null;
        if ($receipt && '' !== $order->dueDate) {
            $errors['dueDate'] = 'Un ticket de caisse est payé sur le champ : il n’a pas d’échéance.';
        } elseif ('' !== $order->dueDate) {
            $dueDate = DateValue::parse($order->dueDate);
            if (null === $dueDate) {
                $errors['dueDate'] = 'Une date au format JJ/MM/AAAA.';
            } elseif (null !== $date && $dueDate < $date) {
                $errors['dueDate'] = 'L’échéance ne peut pas précéder la date '.$what.'.';
            }
        }

        $deliveryDate = null;
        if ('' !== $order->deliveryDate) {
            $deliveryDate = DateValue::parse($order->deliveryDate);
            if (null === $deliveryDate) {
                $errors['deliveryDate'] = 'Une date au format JJ/MM/AAAA.';
            }
        }
        $shipping = null;
        if (null !== $order->shipping && 0 !== $order->shipping) {
            if ($order->shipping < 0) {
                $errors['shipping'] = 'Des frais de port positifs, ou rien.';
            } else {
                $shipping = Money::cents($order->shipping);
            }
        }

        $lines = [];
        foreach ($order->lines as $i => $row) {
            if (InvoiceOrder::isBlank($row)) {
                continue;
            }
            $line = self::line($row, 'line.'.$i.'.', $errors);
            if (null !== $line) {
                $lines[] = $line;
                if ($facturX && !$line->rate->isPositive()) {
                    $errors['line.'.$i.'.rate'] = 'En Factur-X, chaque ligne porte un taux de TVA positif.';
                }
                if ($facturX && $line->unitPrice->isNegative()) {
                    $errors['line.'.$i.'.price'] = 'En Factur-X, une remise se donne en pourcentage sur sa ligne : un prix négatif serait rejeté par la plateforme (BR-27, G1.16).';
                }
            }
        }
        $complete = [] === array_filter(array_keys($errors), static fn (string $key): bool => str_starts_with($key, 'line.'));
        if ($complete && [] === $lines) {
            $errors['lines'] = 'Décrivez au moins une ligne '.$what.'.';
        } elseif ($complete && !Money::sum([...array_map(static fn (InvoiceLine $line): Money => $line->amount(), $lines), $shipping ?? Money::zero()])->isPositive()) {
            $errors['lines'] = 'Le total hors taxe '.$what.' est positif : une remise ne dépasse pas les lignes.';
        }

        $mention = null;
        if ('' !== $order->missingMention) {
            $mention = InvoiceMention::tryFrom($order->missingMention);
            if (null === $mention) {
                $errors['missingMention'] = 'Choisissez une mention de la liste.';
            } elseif ($receipt && !\in_array($mention, [InvoiceMention::Number, InvoiceMention::SupplierSiren, InvoiceMention::SupplierVatNumber], true)) {
                $errors['missingMention'] = 'Un ticket de caisse ne porte, parmi ces mentions, que son numéro et l’identité du commerçant.';
            } elseif ($facturX && \in_array($mention, self::FACTURX_MENTIONS, true)) {
                $errors['missingMention'] = 'Une Factur-X sans cette mention serait rejetée par la plateforme : elle n’arriverait jamais.';
            }
        }
        $faults = [];
        foreach (InvoiceFault::cases() as $fault) {
            if (\in_array($fault->value, $order->faults, true)) {
                $faults[] = $fault;
            }
        }
        $has = static fn (InvoiceFault $fault): bool => \in_array($fault, $faults, true);
        if ($receipt && $has(InvoiceFault::WrongRecipient)) {
            $errors['faults'] = 'Un ticket de caisse ne nomme pas son client : pas de mauvais destinataire.';
        } elseif ($facturX && $has(InvoiceFault::Duplicate)) {
            $errors['faults'] = 'Un doublon serait rejeté par la plateforme : en Factur-X, il n’arriverait jamais.';
        } elseif ($facturX && [] !== array_filter($faults, static fn (InvoiceFault $fault): bool => !$fault->inFacturX())) {
            $errors['faults'] = 'Un total faux serait rejeté par la plateforme (BR-CO-15) : en Factur-X, il n’arriverait jamais.';
        } elseif (!$facturX && $has(InvoiceFault::OtherCompany)) {
            $errors['faults'] = 'La facture d’une autre société est une Factur-X : choisissez ce format.';
        } elseif ($has(InvoiceFault::OtherCompany) && $has(InvoiceFault::WrongRecipient)) {
            $errors['faults'] = 'Choisissez le mauvais destinataire ou la facture d’une autre société, pas les deux.';
        } elseif ($has(InvoiceFault::OrderMismatch) && (DocumentType::PurchaseInvoice !== $type || '' === $order->orderReference)) {
            $errors['faults'] = 'Un prix différent de la commande demande une facture et la référence de sa commande.';
        }

        $order->errors = $errors;
        if ([] !== $errors || null === $date) {
            return null;
        }
        $orderReference = '' === $order->orderReference ? null : $order->orderReference;

        return new InvoiceOperation($order->supplier, $order->number, $date, $dueDate, $orderReference, $lines, $mention, $faults, $type, $facturX, $category, $deliveryDate, $shipping);
    }

    /**
     * @param array{designation: string, unit: string, quantity: string, price: ?int, discount: string, rate: string} $row
     * @param array<string, string>                                                                                 $errors
     */
    private static function line(array $row, string $key, array &$errors): ?InvoiceLine
    {
        $before = \count($errors);
        if ('' === $row['designation']) {
            $errors[$key.'designation'] = 'Indiquez ce qui est facturé.';
        } elseif (mb_strlen($row['designation']) > self::DESIGNATION) {
            $errors[$key.'designation'] = \sprintf('La désignation tient en %d caractères au plus.', self::DESIGNATION);
        }
        $quantity = self::quantity($row['quantity']);
        if (null === $quantity) {
            $errors[$key.'quantity'] = '' === $row['quantity'] ? 'Indiquez la quantité.' : 'Une quantité positive, trois décimales au plus (2,40).';
        }
        if (null === $row['price']) {
            $errors[$key.'price'] = 'Indiquez le prix unitaire hors taxe.';
        }
        $rate = '' === $row['rate'] ? null : VatRate::parse($row['rate']);
        if (null === $rate) {
            $errors[$key.'rate'] = '' === $row['rate'] ? 'Indiquez le taux de TVA.' : 'Un taux de 0 à 100 %, trois décimales au plus (20 ou 5,5).';
        }
        if (mb_strlen($row['unit']) > self::UNIT) {
            $errors[$key.'unit'] = \sprintf('L’unité tient en %d caractères au plus.', self::UNIT);
        }
        $discount = '' === $row['discount'] ? null : VatRate::parse($row['discount']);
        if ('' !== $row['discount'] && (null === $discount || !$discount->isPositive() || $discount->isGreaterThanOrEqualTo(100))) {
            $errors[$key.'discount'] = 'Une remise de plus de 0 et de moins de 100 %, trois décimales au plus.';
        }
        if (\count($errors) > $before || null === $quantity || null === $row['price'] || null === $rate) {
            return null;
        }

        return new InvoiceLine($row['designation'], $quantity, Money::cents($row['price']), $rate, $row['unit'], $discount);
    }

    private static function quantity(string $typed): ?BigDecimal
    {
        $text = str_replace([',', ' ', "\u{202F}", "\u{00A0}"], ['.', '', '', ''], $typed);
        if (1 !== preg_match('/^\d{1,7}(\.\d{1,3})?$/', $text)) {
            return null;
        }
        try {
            $quantity = BigDecimal::of($text);
        } catch (MathException) {
            return null;
        }

        return $quantity->isPositive() ? $quantity : null;
    }
}
