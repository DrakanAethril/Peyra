<?php

declare(strict_types=1);

namespace App\Enum\Regulatory;

/**
 * The family of a regulatory value, the first segment of its key (« social.smic_hourly »).
 * `agreement` holds the clauses of the collective agreements (« agreement.idcc_3222.notice »),
 * written by their own files (config/regulatory/conventions/), never by a millésime file.
 */
enum RegulatoryDomain: string
{
    case Social = 'social';
    case Fiscal = 'fiscal';
    case Agreement = 'agreement';

    /** @return list<self> the domains a millésime file (config/regulatory/<année>.yaml) writes */
    public static function ofMillesimeFiles(): array
    {
        return [self::Social, self::Fiscal];
    }

    public static function ofKey(string $key): ?self
    {
        return self::tryFrom(explode('.', $key, 2)[0]);
    }

    public function label(): string
    {
        return match ($this) {
            self::Social => 'Social',
            self::Fiscal => 'Fiscal',
            self::Agreement => 'Conventions collectives',
        };
    }
}
