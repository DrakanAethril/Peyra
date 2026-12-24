<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

/** A block of a technical file (lot 13, § 4.4), pure: its number, the employee it is about - none for the employer's blocks -, the line of the file it starts on, and its rubriques. */
final readonly class NeodesBlock
{
    /** @param non-empty-list<NeodesLine> $lines */
    public function __construct(public string $block, public ?string $employee, public int $first, public array $lines)
    {
    }

    public function name(): string
    {
        return NeodesRubrics::blockName($this->block);
    }

    /** The sentence of the guided level. */
    public function purpose(): string
    {
        return NeodesRubrics::blockPurpose($this->block);
    }
}
