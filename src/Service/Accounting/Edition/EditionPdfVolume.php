<?php

declare(strict_types=1);

namespace App\Service\Accounting\Edition;

/**
 * How much of an edition one PDF holds (step 7.7). Gotenberg lays a 1 250-line month of a class's
 * year out in under 3 s, but a whole year (15 000 lines) runs past its 30 s and PHP's: the request
 * died. Above MAX_LINES the edition is not sent to Gotenberg; the screen says so and offers the same
 * edition month by month, each month a window of its own (a period inside one exercise, which the
 * editions already read). A month heavier still is narrowed by the screen's own filters (a range of
 * accounts, a journal).
 */
final readonly class EditionPdfVolume
{
    public const int MAX_LINES = 3000;

    /** @param list<array{from: \DateTimeImmutable, to: \DateTimeImmutable}> $months */
    private function __construct(
        public int $lines,
        public array $months,
    ) {
    }

    public static function of(int $lines, EditionWindow $window): self
    {
        $months = [];
        $start = $window->from->setTime(0, 0);
        $end = $window->to->setTime(0, 0);
        while ($start <= $end) {
            $last = $start->modify('last day of this month');
            $months[] = ['from' => $start, 'to' => $last < $end ? $last : $end];
            $start = $last->modify('+1 day');
        }

        return new self($lines, $months);
    }

    public function fits(): bool
    {
        return $this->lines <= self::MAX_LINES;
    }
}
