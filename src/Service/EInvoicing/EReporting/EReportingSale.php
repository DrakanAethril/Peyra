<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;

/**
 * A validated invoice, credit note or deposit invoice of the dossier, as the e-reporting reads it (lot 6, step
 * 6.3h): its customer - private or professional, the country, the VAT number -, its frozen category of the
 * operation (B, S, M; null when none was chosen), its bases and VAT by rate - net of the cash discount and of the
 * deposits a final invoice deducts, unsigned - and, line by line, the rate, the amount excluding tax and the
 * letter its article's revenue account reads (B for 701 to 703 and 707, S for 704 to 706, null otherwise).
 */
final readonly class EReportingSale
{
    public const string INVOICE = 'invoice';
    public const string CREDIT_NOTE = 'credit_note';
    public const string DEPOSIT = 'deposit';
    /** A day of the till (« ticket Z », step 9D.B): no document of the sales module, no id. */
    public const string TILL = 'till';

    /** The countries that mean « established in France »: none written, or FR. */
    public const array DOMESTIC = ['', 'FR'];

    /**
     * @param list<VatLine>                                         $vatLines
     * @param list<array{rate: string, net: int, letter: ?string}> $lines
     */
    public function __construct(
        public ?int $id,
        public string $number,
        public string $type,
        public \DateTimeImmutable $date,
        public string $customer,
        public bool $individual,
        public string $country,
        public ?string $vatNumber,
        public ?string $category,
        public array $vatLines,
        public array $lines,
    ) {
    }

    /** Established in France: no country, or FR. */
    public function isDomestic(): bool
    {
        return \in_array($this->country, self::DOMESTIC, true);
    }
}
