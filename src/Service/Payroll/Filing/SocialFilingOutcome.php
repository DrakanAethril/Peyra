<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\SocialFiling;

/**
 * What came of a deposit on the simulated social portal (lot 13, § 2.1): a filing kept, accepted or rejected; the
 * anomalies that stopped it before it left (levels G and B); why Peyra could not build it; or the filing made meanwhile
 * by another tab, or by the first of two clicks.
 */
final readonly class SocialFilingOutcome
{
    /** @param list<SocialAnomaly> $anomalies */
    private function __construct(public ?SocialFiling $filing = null, public array $anomalies = [], public ?string $refusal = null, public bool $already = false)
    {
    }

    public static function kept(SocialFiling $filing): self
    {
        return new self($filing);
    }

    /** @param list<SocialAnomaly> $anomalies */
    public static function stopped(array $anomalies): self
    {
        return new self(null, $anomalies);
    }

    public static function refused(string $reason): self
    {
        return new self(null, [], $reason);
    }

    public static function already(SocialFiling $filing): self
    {
        return new self($filing, already: true);
    }
}
