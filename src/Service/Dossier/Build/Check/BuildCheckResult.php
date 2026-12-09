<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Check;

/**
 * A construction's automatic check, its lines in the order of the conception's table (§ 17.5.6): green when every line
 * is. Kept on the construction (DossierBuild::$lastCheck) as toArray() writes it.
 */
final readonly class BuildCheckResult
{
    /** @param list<BuildCheckLine> $lines */
    public function __construct(public array $lines, public \DateTimeImmutable $checkedAt)
    {
    }

    public function isGreen(): bool
    {
        return [] === array_filter($this->lines, static fn (BuildCheckLine $line): bool => !$line->isGreen());
    }

    /** @return list<string> every fault, prefixed by its line's label */
    public function faults(): array
    {
        $faults = [];
        foreach ($this->lines as $line) {
            foreach ($line->faults as $fault) {
                $faults[] = $line->label.' : '.$fault;
            }
        }

        return $faults;
    }

    public function line(string $code): ?BuildCheckLine
    {
        return array_find($this->lines, static fn (BuildCheckLine $line): bool => $line->code === $code);
    }

    /** @return array{green: bool, checkedAt: string, lines: list<array{code: string, label: string, green: bool, faults: list<string>, note: ?string}>} */
    public function toArray(): array
    {
        return [
            'green' => $this->isGreen(),
            'checkedAt' => $this->checkedAt->format(\DATE_ATOM),
            'lines' => array_map(static fn (BuildCheckLine $line): array => $line->toArray(), $this->lines),
        ];
    }
}
