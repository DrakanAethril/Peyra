<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * A line of a form of the tax return as the millésime writes it (fiscal.corporate_tax.form_2050 to
 * form_2053): its cases, one per column of its section (null where the form prints none), its label,
 * the rubric it sits in, and for each case a total computes the cases it adds (`sums`, « -XX »
 * subtracting one).
 */
final readonly class LiasseLine
{
    /**
     * @param list<?string>               $codes
     * @param array<string, list<string>> $sums  case => the cases it adds
     */
    public function __construct(
        public array $codes,
        public string $label,
        public ?string $heading,
        public array $sums,
    ) {
    }

    /** A line whose cases are all computed: a total or a result. */
    public function isTotal(): bool
    {
        return [] !== $this->sums && [] === $this->enteredCodes();
    }

    public function computes(string $code): bool
    {
        return isset($this->sums[$code]);
    }

    /** @return list<string> the cases of the line that are not computed: fed from the books or typed */
    public function enteredCodes(): array
    {
        return array_values(array_filter($this->codes, fn (?string $code): bool => null !== $code && !$this->computes($code)));
    }

    /** @return list<string> */
    public function presentCodes(): array
    {
        return array_values(array_filter($this->codes, static fn (?string $code): bool => null !== $code));
    }
}
