<?php

declare(strict_types=1);

namespace App\Service\Sales;

/**
 * Where the goods of an order, a delivery note or an invoice are delivered, when it is not the
 * customer's address (lot 6, step 6.3a): one of the four new mentions of the e-invoicing reform (FAQ
 * DGFiP 3.4; BG-15 of the electronic invoice). One or two lines, a postal code, a city, a country (ISO
 * 3166, « FR »). Kept as JSON on the document; printed - and written in the XML - only when it differs
 * from the customer's address frozen on the document.
 */
final readonly class DeliveryAddress
{
    /** @param list<string> $lines one or two */
    public function __construct(
        public array $lines,
        public string $postalCode,
        public string $city,
        public string $country = 'FR',
    ) {
    }

    /**
     * Its lines as a customer's address prints them (SalesDocuments::print()): the street lines, the
     * postal code and the city, the country unless France.
     *
     * @return list<string>
     */
    public function printLines(): array
    {
        $lines = [...$this->lines, trim($this->postalCode.' '.$this->city)];
        if ('FR' !== $this->country) {
            $lines[] = $this->country;
        }

        return $lines;
    }

    /**
     * Whether it is another place than the customer's address: compared line by line, ignoring case
     * and repeated spaces.
     *
     * @param list<string> $customerLines the customer's address as printed
     */
    public function differsFrom(array $customerLines): bool
    {
        return array_map(self::normal(...), $this->printLines()) !== array_map(self::normal(...), $customerLines);
    }

    /** @return array{lines: list<string>, postalCode: string, city: string, country: string} */
    public function toArray(): array
    {
        return ['lines' => $this->lines, 'postalCode' => $this->postalCode, 'city' => $this->city, 'country' => $this->country];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $lines = $row['lines'] ?? null;
        $postalCode = $row['postalCode'] ?? null;
        $city = $row['city'] ?? null;
        $country = $row['country'] ?? null;
        if (!\is_array($lines) || !array_is_list($lines) || !\is_string($postalCode) || !\is_string($city) || !\is_string($country)) {
            throw new \UnexpectedValueException('A stored delivery address is {lines, postalCode, city, country}.');
        }
        $texts = [];
        foreach ($lines as $line) {
            if (!\is_string($line)) {
                throw new \UnexpectedValueException('A delivery address line is a text.');
            }
            $texts[] = $line;
        }

        return new self($texts, $postalCode, $city, $country);
    }

    private static function normal(string $line): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $line)));
    }
}
