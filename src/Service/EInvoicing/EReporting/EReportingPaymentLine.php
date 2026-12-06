<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\Money;

/**
 * The payments of one invoice to a professional established outside France received on one day (lot 6, step
 * 6.3i), transmitted invoice by invoice: the invoice's number and date, the day of receipt, the customer, its
 * country and identifier, the amount received by rate - and the invoice's total by rate, against which the
 * platform checks it.
 */
final readonly class EReportingPaymentLine
{
    /**
     * @param array<array-key, Money> $byRate rate => amount received that day (a numeric key reads as an int)
     * @param array<array-key, Money> $totals rate => the invoice's total including tax
     */
    public function __construct(
        public ?int $id,
        public string $number,
        public \DateTimeImmutable $invoiceDate,
        public \DateTimeImmutable $paidOn,
        public string $party,
        public string $country,
        public ?string $partyId,
        public array $byRate,
        public array $totals,
    ) {
    }

    public function amount(): Money
    {
        return Money::sum(array_values($this->byRate));
    }

    /** What the line is known by from one reading to the next: its invoice and its day. */
    public function key(): string
    {
        return $this->number.'|'.$this->paidOn->format('Y-m-d');
    }

    /** @return array{number: string, invoiceDate: string, paidOn: string, party: string, country: string, partyId: ?string, byRate: list<array{rate: string, amount: int}>, totals: list<array{rate: string, amount: int}>, currency: string} */
    public function toArray(): array
    {
        return [
            'number' => $this->number,
            'invoiceDate' => $this->invoiceDate->format('Y-m-d'),
            'paidOn' => $this->paidOn->format('Y-m-d'),
            'party' => $this->party,
            'country' => $this->country,
            'partyId' => $this->partyId,
            'byRate' => self::rows($this->byRate),
            'totals' => self::rows($this->totals),
            'currency' => 'EUR',
        ];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $invoiceDate = \is_string($row['invoiceDate'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $row['invoiceDate']) : false;
        $paidOn = \is_string($row['paidOn'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $row['paidOn']) : false;
        $partyId = $row['partyId'] ?? null;
        if (false === $invoiceDate || false === $paidOn || !\is_string($row['number'] ?? null) || !\is_string($row['party'] ?? null) || !\is_string($row['country'] ?? null) || (null !== $partyId && !\is_string($partyId))) {
            throw new \UnexpectedValueException('A stored payment line is {number, invoiceDate, paidOn, party, country, partyId, byRate, totals}.');
        }

        return new self(null, $row['number'], $invoiceDate, $paidOn, $row['party'], $row['country'], $partyId, self::amounts($row['byRate'] ?? null), self::amounts($row['totals'] ?? null));
    }

    /**
     * @param array<array-key, Money> $amounts
     *
     * @return list<array{rate: string, amount: int}>
     */
    private static function rows(array $amounts): array
    {
        $rows = [];
        foreach ($amounts as $rate => $amount) {
            $rows[] = ['rate' => (string) $rate, 'amount' => $amount->cents];
        }

        return $rows;
    }

    /** @return array<array-key, Money> */
    private static function amounts(mixed $rows): array
    {
        if (!\is_array($rows)) {
            throw new \UnexpectedValueException('Amounts by rate are a list of {rate, amount}.');
        }
        $amounts = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !\is_string($row['rate'] ?? null) || !\is_int($row['amount'] ?? null)) {
                throw new \UnexpectedValueException('Amounts by rate are a list of {rate, amount}.');
            }
            $amounts[$row['rate']] = Money::cents($row['amount']);
        }

        return $amounts;
    }
}
