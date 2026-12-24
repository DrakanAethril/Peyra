<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Service\Document\Generator\InvoiceOrder;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/documents.yaml` read and checked for its shape (review 2.12a): the pièces of
 * January, each as the generator's form takes it - read here into an InvoiceOrder, which
 * InvoiceRules then checks like the teacher's form (a fault fails the installation, named).
 */
final readonly class DemoDocumentFile
{
    /** @param list<InvoiceOrder> $orders */
    private function __construct(public array $orders)
    {
    }

    /** @param string $key the list the file keeps its pièces under: `pieces`, or `open_pieces` (einvoicing.yaml: left « à traiter ») */
    public static function read(string $path, string $key = 'pieces'): self
    {
        return self::fromArray(Yaml::parseFile($path), $path, $key);
    }

    /** The part already parsed (a file's YAML); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin, string $key = 'pieces'): self
    {
        $list = \is_array($data) ? ($data[$key] ?? ('pieces' === $key ? null : [])) : null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException($origin.' : une liste « '.$key.' » est attendue.');
        }
        $orders = [];
        foreach ($list as $index => $piece) {
            $orders[] = self::orderOf($piece, 'documents.yaml : '.$key.'['.$index.']');
        }

        return new self($orders);
    }

    /**
     * One pièce as the generator's form takes it: supplier, number, date, `due`, `order`, `delivery`,
     * `shipping`, its lines (`unit` and `discount` optional) and the generator's `faults` (`duplicate`: the pièce arrives twice) and its `format` (`facturx`: the pièce carries its XML, step 6.3k), its `category` (an OperationCategory, `goods` without it) - shared with the
     * mission's pièces (DemoMissionFile).
     */
    public static function orderOf(mixed $piece, string $where): InvoiceOrder
    {
        if (!\is_array($piece) || !\is_array($piece['lines'] ?? null) || !array_is_list($piece['lines']) || \count($piece['lines']) > InvoiceOrder::LINE_ROWS) {
            throw new \InvalidArgumentException($where.' : un dictionnaire avec ses lignes (six au plus) est attendu.');
        }
        $parameters = [
            'kind' => self::text($piece['kind'] ?? ''),
            'format' => self::text($piece['format'] ?? ''),
            'category' => self::text($piece['category'] ?? ''),
            'supplier' => self::text($piece['supplier'] ?? null),
            'number' => self::text($piece['number'] ?? null),
            'date' => self::text($piece['date'] ?? null),
            'dueDate' => self::text($piece['due'] ?? ''),
            'orderReference' => self::text($piece['order'] ?? ''),
            'deliveryDate' => self::text($piece['delivery'] ?? ''),
            'shipping' => self::cents($piece['shipping'] ?? null, $where.'.shipping'),
            'faults' => array_map(self::text(...), \is_array($piece['faults'] ?? null) ? array_values($piece['faults']) : []),
        ];
        foreach ($piece['lines'] as $i => $line) {
            $price = \is_array($line) ? self::text($line['price'] ?? null) : '';
            if (!\is_array($line) || 1 !== preg_match('/^-?\d{1,13}\.\d{2}$/', $price)) {
                throw new \InvalidArgumentException($where.'.lines['.$i.'] : un prix en euros, deux décimales, entre guillemets, est attendu.');
            }
            $parameters['line_designation_'.$i] = self::text($line['designation'] ?? null);
            $parameters['line_unit_'.$i] = self::text($line['unit'] ?? '');
            $parameters['line_quantity_'.$i] = self::text($line['quantity'] ?? null);
            $parameters['line_price_'.$i] = (string) (int) str_replace('.', '', $price);
            $parameters['line_discount_'.$i] = self::text($line['discount'] ?? '');
            $parameters['line_rate_'.$i] = self::text($line['rate'] ?? null);
        }

        return InvoiceOrder::fromParameters($parameters);
    }

    /** Euros with two decimals, between quotes, as the lines' prices; '' for none. */
    private static function cents(mixed $value, string $where): string
    {
        if (null === $value) {
            return '';
        }
        $euros = self::text($value);
        if (1 !== preg_match('/^\d{1,13}\.\d{2}$/', $euros)) {
            throw new \InvalidArgumentException($where.' : un montant en euros, deux décimales, entre guillemets, est attendu.');
        }

        return (string) (int) str_replace('.', '', $euros);
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
