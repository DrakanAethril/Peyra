<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\GapType;

/**
 * One gap between an expected entry and what the student wrote (step 2.11a): its type, the expected
 * entry it concerns (its index in the answer key; null for an entry in excess), the student's
 * entries concerned (their ids), the line's account and third party for a gap on a line (the
 * expected ones, else the student's), and the two values: an account number, a third party's code,
 * a journal's code, a day (Y-m-d) or a net amount in cents (debit positive, credit negative).
 */
final readonly class Gap
{
    /** @param list<int> $submitted */
    public function __construct(
        public GapType $type,
        public ?int $entry,
        public array $submitted,
        public ?string $account = null,
        public ?string $thirdParty = null,
        public ?string $expected = null,
        public ?string $found = null,
    ) {
    }

    /**
     * What makes two students' gaps the same error (the view by error, « 12 étudiants ont utilisé
     * 607 au lieu de 601 »): everything but which of their entries it is.
     */
    public function signature(): string
    {
        return implode('|', [$this->type->value, $this->entry ?? '', $this->account ?? '', $this->thirdParty ?? '', $this->expected ?? '', $this->found ?? '']);
    }
}
