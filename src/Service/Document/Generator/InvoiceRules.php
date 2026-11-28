<?php

declare(strict_types=1);

namespace App\Service\Document\Generator;

use App\Enum\Document\DocumentType;
use App\Enum\Document\InvoiceFault;
use App\Enum\Document\InvoiceMention;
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
 */
final class InvoiceRules
{
    private const int TEXT = 40;
    private const int DESIGNATION = 120;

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

        $lines = [];
        foreach ($order->lines as $i => $row) {
            if ('' === $row['designation'] && '' === $row['quantity'] && null === $row['price'] && '' === $row['rate']) {
                continue;
            }
            $line = self::line($row, 'line.'.$i.'.', $errors);
            if (null !== $line) {
                $lines[] = $line;
            }
        }
        $complete = [] === array_filter(array_keys($errors), static fn (string $key): bool => str_starts_with($key, 'line.'));
        if ($complete && [] === $lines) {
            $errors['lines'] = 'Décrivez au moins une ligne '.$what.'.';
        } elseif ($complete && !Money::sum(array_map(static fn (InvoiceLine $line): Money => $line->amount(), $lines))->isPositive()) {
            $errors['lines'] = 'Le total hors taxe '.$what.' est positif : une remise ne dépasse pas les lignes.';
        }

        $mention = null;
        if ('' !== $order->missingMention) {
            $mention = InvoiceMention::tryFrom($order->missingMention);
            if (null === $mention) {
                $errors['missingMention'] = 'Choisissez une mention de la liste.';
            } elseif ($receipt && !\in_array($mention, [InvoiceMention::Number, InvoiceMention::SupplierSiren, InvoiceMention::SupplierVatNumber], true)) {
                $errors['missingMention'] = 'Un ticket de caisse ne porte, parmi ces mentions, que son numéro et l’identité du commerçant.';
            }
        }
        $faults = [];
        foreach (InvoiceFault::cases() as $fault) {
            if (\in_array($fault->value, $order->faults, true)) {
                $faults[] = $fault;
            }
        }
        if ($receipt && \in_array(InvoiceFault::WrongRecipient, $faults, true)) {
            $errors['faults'] = 'Un ticket de caisse ne nomme pas son client : pas de mauvais destinataire.';
        }

        $order->errors = $errors;
        if ([] !== $errors || null === $date) {
            return null;
        }
        $orderReference = '' === $order->orderReference ? null : $order->orderReference;

        return new InvoiceOperation($order->supplier, $order->number, $date, $dueDate, $orderReference, $lines, $mention, $faults, $type);
    }

    /**
     * @param array{designation: string, quantity: string, price: ?int, rate: string} $row
     * @param array<string, string>                                                   $errors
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
        if (\count($errors) > $before || null === $quantity || null === $row['price'] || null === $rate) {
            return null;
        }

        return new InvoiceLine($row['designation'], $quantity, Money::cents($row['price']), $rate);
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
