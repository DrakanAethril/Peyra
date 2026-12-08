<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

/**
 * What DossierPlausibility answers (conception § 17.4.4): the signals, never a refusal, and the names to reread - the
 * people, the companies and the addresses of the dossier, for the teacher's attestation.
 *
 * @phpstan-type NameToReread array{kind: string, value: string, path: string}
 */
final readonly class PlausibilityReport
{
    /**
     * @param list<PlausibilitySignal> $signals
     * @param list<NameToReread>       $names   « person », « company » or « address »
     */
    public function __construct(public array $signals, public array $names)
    {
    }

    /** @return list<string> the codes of the signals, in order */
    public function codes(): array
    {
        return array_map(static fn (PlausibilitySignal $signal): string => $signal->code, $this->signals);
    }

    /** @return list<PlausibilitySignal> */
    public function ofCode(string $code): array
    {
        return array_values(array_filter($this->signals, static fn (PlausibilitySignal $signal): bool => $signal->code === $code));
    }

    /**
     * @return array{signals: list<array{code: string, level: string, message: string, month: ?string, path: ?string}>, names: list<NameToReread>}
     */
    public function toArray(): array
    {
        return ['signals' => array_map(static fn (PlausibilitySignal $signal): array => $signal->toArray(), $this->signals), 'names' => $this->names];
    }
}
