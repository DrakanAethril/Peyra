<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/**
 * One calendar day of an arrest: what the law would pay, what the agreement would pay (null: waiting, no seniority,
 * rights exhausted), and the right retained - the higher rate, the law on a tie.
 */
final readonly class SickPayDay
{
    public function __construct(
        public \DateTimeImmutable $day,
        public ?SickPayRight $legal,
        public ?SickPayRight $agreement,
        public ?SickPayRight $retained,
    ) {
    }
}
