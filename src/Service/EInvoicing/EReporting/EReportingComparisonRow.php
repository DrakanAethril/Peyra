<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\Money;

/**
 * One line of the teacher's comparison of a transmission (lot 6, step 6.3i): its section (B2C, international), what
 * names it (a day, a category and a rate; an invoice; a day of receipt and a rate), then, filed and as the documents
 * give it, its category and up to two amounts - base and VAT for a transaction, the amount received for a payment;
 * null on the side that does not have the line.
 */
final readonly class EReportingComparisonRow
{
    public function __construct(
        public string $section,
        public string $label,
        public ?string $filedCategory,
        public ?string $expectedCategory,
        public ?Money $filedFirst,
        public ?Money $expectedFirst,
        public ?Money $filedSecond,
        public ?Money $expectedSecond,
    ) {
    }

    public function isMissing(): bool
    {
        return null === $this->filedFirst;
    }

    public function isExtra(): bool
    {
        return null === $this->expectedFirst;
    }

    /** The filed line differs from the documents': absent, in excess, another category or another amount. */
    public function hasGap(): bool
    {
        return $this->isMissing() || $this->isExtra() || $this->filedCategory !== $this->expectedCategory
            || !self::same($this->filedFirst, $this->expectedFirst) || !self::same($this->filedSecond, $this->expectedSecond);
    }

    private static function same(?Money $a, ?Money $b): bool
    {
        return null === $a ? null === $b : null !== $b && $a->equals($b);
    }
}
