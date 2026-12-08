<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Banking\PaymentDirection;
use App\Enum\ThirdParty\PaymentMethod;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/day_to_day.yaml` read and checked for its shape (review 2.12a): the payments of
 * the end of March and an inventory counted in part. What they write is the doors' to decide
 * (Payments, StockCounts): a refusal fails the installation, named.
 */
final readonly class DemoDayToDayFile
{
    /**
     * @param list<array{direction: PaymentDirection, method: PaymentMethod, thirdParty: string, journal: string, date: \DateTimeImmutable, reference: string, amount: Money, invoices: list<string>}> $payments
     * @param list<array{date: \DateTimeImmutable, location: string, counted: array<string, BigDecimal>}>                                                                                                $counts
     */
    private function __construct(public array $payments, public array $counts)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data) || !\is_array($data['payments'] ?? null) || !\is_array($data['stock_counts'] ?? null)) {
            throw new \InvalidArgumentException($origin.' : les listes « payments » et « stock_counts » sont attendues.');
        }
        $payments = [];
        foreach ($data['payments'] as $index => $row) {
            $where = 'day_to_day.yaml : payments['.$index.']';
            $direction = \is_array($row) && \is_string($row['direction'] ?? null) ? PaymentDirection::tryFrom($row['direction']) : null;
            $method = \is_array($row) && \is_string($row['method'] ?? null) ? PaymentMethod::tryFrom($row['method']) : null;
            $amount = \is_array($row) ? self::text($row['amount'] ?? null) : '';
            $invoices = \is_array($row) ? ($row['invoices'] ?? []) : null;
            if (!\is_array($row) || null === $direction || null === $method || 1 !== preg_match('/^\d{1,13}\.\d{2}$/', $amount) || !\is_array($invoices) || !array_is_list($invoices)) {
                throw new \InvalidArgumentException($where.' : sens, mode, montant en euros et factures sont attendus.');
            }
            $payments[] = [
                'direction' => $direction,
                'method' => $method,
                'thirdParty' => self::text($row['third_party'] ?? null),
                'journal' => self::text($row['journal'] ?? null),
                'date' => self::day($row['date'] ?? null, $where),
                'reference' => self::text($row['reference'] ?? null),
                'amount' => Money::cents((int) str_replace('.', '', $amount)),
                'invoices' => array_map(self::text(...), $invoices),
            ];
        }
        $counts = [];
        foreach ($data['stock_counts'] as $index => $row) {
            $where = 'day_to_day.yaml : stock_counts['.$index.']';
            if (!\is_array($row) || !\is_array($row['counted'] ?? null)) {
                throw new \InvalidArgumentException($where.' : un jour, un dépôt et les quantités comptées sont attendus.');
            }
            $counted = [];
            foreach ($row['counted'] as $article => $quantity) {
                try {
                    $counted[(string) $article] = BigDecimal::of(self::text($quantity));
                } catch (MathException) {
                    throw new \InvalidArgumentException($where.'.counted.'.$article.' : une quantité entre guillemets est attendue.');
                }
            }
            $counts[] = ['date' => self::day($row['date'] ?? null, $where), 'location' => self::text($row['location'] ?? null), 'counted' => $counted];
        }

        return new self($payments, $counts);
    }

    private static function day(mixed $value, string $where): \DateTimeImmutable
    {
        $day = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return false === $day ? throw new \InvalidArgumentException($where.'.date : un jour AAAA-MM-JJ est attendu.') : $day;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
