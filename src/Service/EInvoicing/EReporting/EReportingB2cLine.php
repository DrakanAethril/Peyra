<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\Money;

/**
 * One line of the B2C transactions (lot 6, step 6.3h): a day, a category (TLB1, TPS1, TNT1), a rate, the base
 * excluding tax and the VAT of the documents of that day - a credit note in negative -, and those documents.
 */
final readonly class EReportingB2cLine
{
    /** @param list<array{id: ?int, number: string}> $sources */
    public function __construct(
        public \DateTimeImmutable $day,
        public string $category,
        public string $rate,
        public Money $base,
        public Money $vat,
        public array $sources,
    ) {
    }

    /** @return array{day: string, category: string, rate: string, base: int, vat: int, documents: list<string>} */
    public function toArray(): array
    {
        return ['day' => $this->day->format('Y-m-d'), 'category' => $this->category, 'rate' => $this->rate, 'base' => $this->base->cents, 'vat' => $this->vat->cents, 'documents' => array_map(static fn (array $source): string => $source['number'], $this->sources)];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $day = \is_string($row['day'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $row['day']) : false;
        $documents = $row['documents'] ?? null;
        if (false === $day || !\is_string($row['category'] ?? null) || !\is_string($row['rate'] ?? null) || !\is_int($row['base'] ?? null) || !\is_int($row['vat'] ?? null) || !\is_array($documents)) {
            throw new \UnexpectedValueException('A stored B2C line is {day, category, rate, base, vat, documents}.');
        }

        return new self($day, $row['category'], $row['rate'], Money::cents($row['base']), Money::cents($row['vat']), array_values(array_map(static fn (mixed $number): array => ['id' => null, 'number' => \is_string($number) ? $number : ''], $documents)));
    }
}
