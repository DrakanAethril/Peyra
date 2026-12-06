<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

/**
 * What a transmission of the e-reporting carries (lot 6, steps 6.3h and 6.3i; plan, donnees/facture-electronique/
 * e-reporting.yaml, `transaction_data` and `payment_data`): the declarant's SIREN, the option for the debits, then
 * either the transactions - the B2C lines aggregated by day, category and rate, the international invoices one by
 * one, and, never transmitted, the domestic B2B invoices of the period, which go through the platform (the
 * screen's « Pourquoi cette facture n'est pas ici ») - or the payments - B2C by day of receipt and rate,
 * international invoice by invoice -, never both (G6.29: EReportingTransactions fills the first, EReportingPayments
 * the second). Frozen in a filing as toArray() writes it.
 */
final readonly class EReportingContent
{
    /**
     * @param list<EReportingB2cLine>                                                            $b2c
     * @param list<EReportingInternationalLine>                                                  $international
     * @param list<array{id: ?int, number: string, customer: string, date: \DateTimeImmutable}> $outOfScope
     * @param list<EReportingB2cPaymentLine>                                                     $b2cPayments
     * @param list<EReportingPaymentLine>                                                        $internationalPayments
     */
    public function __construct(
        public string $siren,
        public bool $debitsOption,
        public array $b2c,
        public array $international,
        public array $outOfScope = [],
        public array $b2cPayments = [],
        public array $internationalPayments = [],
    ) {
    }

    /** A period without operation asks for nothing (« Rien à transmettre »). */
    public function isEmpty(): bool
    {
        return [] === $this->b2c && [] === $this->international && [] === $this->b2cPayments && [] === $this->internationalPayments;
    }

    /** @return array{siren: string, debitsOption: bool, b2c: list<array{day: string, category: string, rate: string, base: int, vat: int, documents: list<string>}>, international: list<array<string, mixed>>, b2cPayments: list<array{day: string, rate: string, amount: int, documents: list<string>}>, internationalPayments: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'siren' => $this->siren,
            'debitsOption' => $this->debitsOption,
            'b2c' => array_map(static fn (EReportingB2cLine $line): array => $line->toArray(), $this->b2c),
            'international' => array_map(static fn (EReportingInternationalLine $line): array => $line->toArray(), $this->international),
            'b2cPayments' => array_map(static fn (EReportingB2cPaymentLine $line): array => $line->toArray(), $this->b2cPayments),
            'internationalPayments' => array_map(static fn (EReportingPaymentLine $line): array => $line->toArray(), $this->internationalPayments),
        ];
    }

    /** @param array<mixed> $row as toArray() wrote it */
    public static function fromArray(array $row): self
    {
        $b2c = $row['b2c'] ?? null;
        $international = $row['international'] ?? null;
        $b2cPayments = $row['b2cPayments'] ?? [];
        $internationalPayments = $row['internationalPayments'] ?? [];
        if (!\is_string($row['siren'] ?? null) || !\is_bool($row['debitsOption'] ?? null) || !\is_array($b2c) || !\is_array($international) || !\is_array($b2cPayments) || !\is_array($internationalPayments)) {
            throw new \UnexpectedValueException('A stored e-reporting content is {siren, debitsOption, b2c, international, b2cPayments, internationalPayments}.');
        }

        return new self(
            $row['siren'],
            $row['debitsOption'],
            array_values(array_map(static fn (mixed $line): EReportingB2cLine => EReportingB2cLine::fromArray(\is_array($line) ? $line : []), $b2c)),
            array_values(array_map(static fn (mixed $line): EReportingInternationalLine => EReportingInternationalLine::fromArray(\is_array($line) ? $line : []), $international)),
            [],
            array_values(array_map(static fn (mixed $line): EReportingB2cPaymentLine => EReportingB2cPaymentLine::fromArray(\is_array($line) ? $line : []), $b2cPayments)),
            array_values(array_map(static fn (mixed $line): EReportingPaymentLine => EReportingPaymentLine::fromArray(\is_array($line) ? $line : []), $internationalPayments)),
        );
    }
}
