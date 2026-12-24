<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

/**
 * The technical file of a filing (lot 13, § 4), pure: the blocks it writes, in the order of the norm, and what it leaves
 * out. The file and its preview read the same lines: neither can say something the other does not.
 */
final readonly class NeodesFile
{
    /** The end of a line, which the last one has too. */
    private const string EOL = "\r\n";

    /**
     * @param list<NeodesBlock>    $blocks
     * @param list<NeodesOmission> $omissions
     */
    public function __construct(public string $name, public array $blocks, public array $omissions)
    {
    }

    /** @return list<NeodesLine> */
    public function lines(): array
    {
        return array_merge(...array_map(static fn (NeodesBlock $block): array => $block->lines, $this->blocks));
    }

    /** What is downloaded: ISO/IEC 8859-1, one rubrique a line. */
    public function bytes(): string
    {
        return NeodesText::bytes(implode('', array_map(static fn (NeodesLine $line): string => $line->text().self::EOL, $this->lines())));
    }

    /** @return list<NeodesBlock> the employer's blocks and the total, with those of one employee between them */
    public function blocksOf(?string $employee): array
    {
        return array_values(array_filter($this->blocks, static fn (NeodesBlock $block): bool => null === $block->employee || $block->employee === $employee));
    }
}
