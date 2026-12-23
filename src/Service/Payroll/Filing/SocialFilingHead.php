<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\SocialFilingNature;

/**
 * What a filing on the simulated social portal is, without what it declares (lot 13, step 13.5): enough to say what was
 * filed, when, and what became of it, for a dossier or a whole class, the content of a month's DSN - some 150 KB -
 * never read. Read by SocialFilingRepository::findHeads().
 */
final readonly class SocialFilingHead
{
    public function __construct(
        public int $dossierId,
        public string $number,
        public SocialFilingNature $nature,
        public \DateTimeImmutable $periodStart,
        public ?string $employeeNumber,
        public bool $accepted,
        public ?string $replacesNumber,
        public \DateTimeImmutable $filedOn,
        public \DateTimeImmutable $dueOn,
        public bool $filedByStudent,
    ) {
    }

    /** Filed after its due date. */
    public function isLate(): bool
    {
        return $this->filedOn > $this->dueOn;
    }

    /** What it is about, whatever its number: the DSN of a month, or an event of an employee. */
    public function subject(): string
    {
        return $this->nature->value.'|'.(SocialFilingNature::Monthly === $this->nature ? $this->periodStart->format('Y-m') : $this->employeeNumber);
    }
}
