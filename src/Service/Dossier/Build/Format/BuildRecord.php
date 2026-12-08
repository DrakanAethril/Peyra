<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * An object of a document once its shape is read: each key's value converted (an amount to Money, a quantity or a
 * rate to BigDecimal, a date or a month to its day, an object to a BuildRecord, a list to a list), an absent optional
 * key absent. The shape has checked every type: a getter that finds another is a fault of the code, not of the
 * document. `raw()` is the object as the document wrote it, for a reader of `fixtures/demo/` whose shape is the same.
 */
final readonly class BuildRecord
{
    /**
     * @param array<string, mixed> $values
     * @param array<array-key, mixed> $raw
     */
    public function __construct(private array $values, private array $raw)
    {
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->values);
    }

    /** @return array<array-key, mixed> */
    public function raw(): array
    {
        return $this->raw;
    }

    /** @return list<string> the keys present */
    public function keys(): array
    {
        return array_keys($this->values);
    }

    public function text(string $key): string
    {
        return $this->optionalText($key) ?? throw self::missing($key);
    }

    public function optionalText(string $key): ?string
    {
        $value = $this->values[$key] ?? null;

        return null === $value ? null : (\is_string($value) ? $value : throw self::wrong($key));
    }

    public function money(string $key): Money
    {
        return $this->optionalMoney($key) ?? throw self::missing($key);
    }

    public function optionalMoney(string $key): ?Money
    {
        $value = $this->values[$key] ?? null;

        return null === $value ? null : ($value instanceof Money ? $value : throw self::wrong($key));
    }

    public function decimal(string $key): BigDecimal
    {
        return $this->optionalDecimal($key) ?? throw self::missing($key);
    }

    public function optionalDecimal(string $key): ?BigDecimal
    {
        $value = $this->values[$key] ?? null;

        return null === $value ? null : ($value instanceof BigDecimal ? $value : throw self::wrong($key));
    }

    public function date(string $key): \DateTimeImmutable
    {
        return $this->optionalDate($key) ?? throw self::missing($key);
    }

    public function optionalDate(string $key): ?\DateTimeImmutable
    {
        $value = $this->values[$key] ?? null;

        return null === $value ? null : ($value instanceof \DateTimeImmutable ? $value : throw self::wrong($key));
    }

    public function int(string $key): int
    {
        $value = $this->values[$key] ?? null;

        return \is_int($value) ? $value : throw self::wrong($key);
    }

    public function optionalInt(string $key): ?int
    {
        return $this->has($key) ? $this->int($key) : null;
    }

    /** An absent optional boolean is false. */
    public function bool(string $key): bool
    {
        $value = $this->values[$key] ?? false;

        return \is_bool($value) ? $value : throw self::wrong($key);
    }

    public function record(string $key): self
    {
        return $this->optionalRecord($key) ?? throw self::missing($key);
    }

    public function optionalRecord(string $key): ?self
    {
        $value = $this->values[$key] ?? null;

        return null === $value ? null : ($value instanceof self ? $value : throw self::wrong($key));
    }

    /** @return list<self> an absent optional list is empty */
    public function records(string $key): array
    {
        $out = [];
        foreach ($this->listOf($key) as $value) {
            $out[] = $value instanceof self ? $value : throw self::wrong($key);
        }

        return $out;
    }

    /** @return list<string> */
    public function texts(string $key): array
    {
        $out = [];
        foreach ($this->listOf($key) as $value) {
            $out[] = \is_string($value) ? $value : throw self::wrong($key);
        }

        return $out;
    }

    /** @return array<string, mixed> a table keyed by its code (an absent optional table is empty) */
    public function table(string $key): array
    {
        $value = $this->values[$key] ?? [];
        if (!\is_array($value)) {
            throw self::wrong($key);
        }
        $out = [];
        foreach ($value as $code => $item) {
            $out[(string) $code] = $item;
        }

        return $out;
    }

    /** @return list<mixed> */
    private function listOf(string $key): array
    {
        $value = $this->values[$key] ?? [];

        return \is_array($value) && array_is_list($value) ? $value : throw self::wrong($key);
    }

    private static function missing(string $key): \LogicException
    {
        return new \LogicException(\sprintf('The key « %s » is required by the shape and absent.', $key));
    }

    private static function wrong(string $key): \LogicException
    {
        return new \LogicException(\sprintf('The key « %s » does not hold what the shape declares.', $key));
    }
}
