<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\Money;

/**
 * One line of the B2C payments (lot 6, step 6.3i): a day of receipt, a VAT rate, the amount received that day at
 * that rate (including tax), and the invoices it settles.
 */
final readonly class EReportingB2cPaymentLine
{
    /** @param list<array{id: ?int, number: string}> $sources */
    public function __construct(
        public \DateTimeImmutable $day,
        public string $rate,
        public Money $amount,
        public array $sources,
    ) {
    }

    /** @return array{day: string, rate: string, amount: int, documents: list<string>} */
    public function toArray(): array
    {
        return ['day' => $this->day->format('Y-m-d'), 'rate' => $this->rate, 'amount' => $this->amount->cents, 'documents' => array_map(static fn (array $source): string => $source['number'], $this->sources)];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $day = \is_string($row['day'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $row['day']) : false;
        $documents = $row['documents'] ?? null;
        if (false === $day || !\is_string($row['rate'] ?? null) || !\is_int($row['amount'] ?? null) || !\is_array($documents)) {
            throw new \UnexpectedValueException('A stored B2C payment line is {day, rate, amount, documents}.');
        }

        return new self($day, $row['rate'], Money::cents($row['amount']), array_values(array_map(static fn (mixed $number): array => ['id' => null, 'number' => \is_string($number) ? $number : ''], $documents)));
    }
}
