<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

/**
 * What a transmission of transactions carries (lot 6, step 6.3h; plan, donnees/facture-electronique/
 * e-reporting.yaml, `transaction_data`): the declarant's SIREN, the option for the debits, the B2C lines
 * aggregated by day, category and rate, and the international invoices one by one - and, never transmitted, the
 * domestic B2B invoices of the period, which go through the platform (the screen's « Pourquoi cette facture n'est
 * pas ici »). Frozen in a filing as toArray() writes it.
 */
final readonly class EReportingContent
{
    /**
     * @param list<EReportingB2cLine>                                                            $b2c
     * @param list<EReportingInternationalLine>                                                  $international
     * @param list<array{id: ?int, number: string, customer: string, date: \DateTimeImmutable}> $outOfScope
     */
    public function __construct(
        public string $siren,
        public bool $debitsOption,
        public array $b2c,
        public array $international,
        public array $outOfScope = [],
    ) {
    }

    /** A period without operation asks for nothing (« Rien à transmettre »). */
    public function isEmpty(): bool
    {
        return [] === $this->b2c && [] === $this->international;
    }

    /** @return array{siren: string, debitsOption: bool, b2c: list<array{day: string, category: string, rate: string, base: int, vat: int, documents: list<string>}>, international: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'siren' => $this->siren,
            'debitsOption' => $this->debitsOption,
            'b2c' => array_map(static fn (EReportingB2cLine $line): array => $line->toArray(), $this->b2c),
            'international' => array_map(static fn (EReportingInternationalLine $line): array => $line->toArray(), $this->international),
        ];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $b2c = $row['b2c'] ?? null;
        $international = $row['international'] ?? null;
        if (!\is_string($row['siren'] ?? null) || !\is_bool($row['debitsOption'] ?? null) || !\is_array($b2c) || !\is_array($international)) {
            throw new \UnexpectedValueException('A stored e-reporting content is {siren, debitsOption, b2c, international}.');
        }

        return new self(
            $row['siren'],
            $row['debitsOption'],
            array_values(array_map(static fn (mixed $line): EReportingB2cLine => EReportingB2cLine::fromArray(\is_array($line) ? $line : []), $b2c)),
            array_values(array_map(static fn (mixed $line): EReportingInternationalLine => EReportingInternationalLine::fromArray(\is_array($line) ? $line : []), $international)),
        );
    }
}
