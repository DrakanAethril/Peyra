<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * Where a case of the tax return takes its amount (fixtures/accounting/liasse/<chart>.yaml): posts of
 * the financial statements, in their gross column or their depreciation column, whole or only the
 * accounts `accounts` names. `verified` false: a correspondence Peyra chose, listed in A-VERIFIER.md.
 */
final readonly class LiasseSource
{
    /**
     * @param list<string> $posts
     * @param list<string> $accounts
     */
    public function __construct(
        public string $case,
        public array $posts,
        public bool $depreciation,
        public array $accounts,
        public bool $verified,
        public ?string $note,
    ) {
    }
}
