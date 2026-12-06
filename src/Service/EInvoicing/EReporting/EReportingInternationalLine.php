<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;
use App\Service\Shared\Money;

/**
 * One invoice with a professional established outside France (lot 6, step 6.3h), transmitted invoice by
 * invoice: a sale (invoice, credit note in negative, deposit invoice) or a purchase, its number and date, the
 * party, its country and its identifier (its VAT number), the category of the operation (LB, PS, LBPS; null when
 * none reads) - for a purchase also the one proposed and the key a preparation chooses it by -, its bases and VAT
 * by rate.
 */
final readonly class EReportingInternationalLine
{
    public const string SALE = 'sale';
    public const string PURCHASE = 'purchase';

    /** @param list<VatLine> $byRate */
    public function __construct(
        public string $direction,
        public ?int $id,
        public string $type,
        public string $number,
        public \DateTimeImmutable $date,
        public string $party,
        public string $country,
        public ?string $partyId,
        public ?string $category,
        public ?string $proposedCategory,
        public ?string $key,
        public array $byRate,
    ) {
    }

    public function base(): Money
    {
        return Money::sum(array_map(static fn (VatLine $line): Money => $line->base, $this->byRate));
    }

    public function vat(): Money
    {
        return Money::sum(array_map(static fn (VatLine $line): Money => $line->vat, $this->byRate));
    }

    /** @return array{direction: string, type: string, number: string, date: string, party: string, country: string, partyId: ?string, category: ?string, byRate: list<array{rate: string, base: int, vat: int}>, currency: string} */
    public function toArray(): array
    {
        return [
            'direction' => $this->direction,
            'type' => $this->type,
            'number' => $this->number,
            'date' => $this->date->format('Y-m-d'),
            'party' => $this->party,
            'country' => $this->country,
            'partyId' => $this->partyId,
            'category' => $this->category,
            'byRate' => array_map(static fn (VatLine $line): array => $line->toArray(), $this->byRate),
            'currency' => 'EUR',
        ];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $date = \is_string($row['date'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $row['date']) : false;
        $byRate = $row['byRate'] ?? null;
        $partyId = $row['partyId'] ?? null;
        $category = $row['category'] ?? null;
        if (false === $date || !\is_string($row['direction'] ?? null) || !\is_string($row['type'] ?? null) || !\is_string($row['number'] ?? null) || !\is_string($row['party'] ?? null)
            || !\is_string($row['country'] ?? null) || (null !== $partyId && !\is_string($partyId)) || (null !== $category && !\is_string($category)) || !\is_array($byRate)) {
            throw new \UnexpectedValueException('A stored international line is {direction, type, number, date, party, country, partyId, category, byRate}.');
        }

        return new self($row['direction'], null, $row['type'], $row['number'], $date, $row['party'], $row['country'], $partyId, $category, null, null, array_values(array_map(static fn (mixed $line): VatLine => VatLine::fromArray(\is_array($line) ? $line : []), $byRate)));
    }
}
