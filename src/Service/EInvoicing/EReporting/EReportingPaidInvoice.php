<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\Money;

/**
 * An invoice or deposit invoice whose VAT is due on receipt, as the e-reporting of payments reads it (lot 6, step
 * 6.3i): its customer - private or professional, the country, the VAT number -, whether it was deposited on the
 * platform (its 212 Encaissée then carries its payments), its total including tax by rate (net of the deposits a final invoice deducts) and the payments allocated to it, oldest first - a
 * dishonoured one left out.
 */
final readonly class EReportingPaidInvoice
{
    /**
     * @param array<array-key, Money>                                    $totalsByRate rate (« 20 », « 5.5 ») => total including tax
     * @param list<array{paidOn: \DateTimeImmutable, amount: Money}> $payments
     */
    public function __construct(
        public ?int $id,
        public string $number,
        public \DateTimeImmutable $date,
        public string $customer,
        public bool $individual,
        public string $country,
        public ?string $vatNumber,
        public bool $deposited,
        public array $totalsByRate,
        public array $payments,
    ) {
    }

    /** Established in France: no country, or FR. */
    public function isDomestic(): bool
    {
        return \in_array($this->country, ['', 'FR'], true);
    }
}
