<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * One student of a distribution as SageDepositBatchRules reads them: the copy they hold (the same
 * for every member of a group), their login, their display name « Prénom Nom » and their sort name
 * « Nom Prénom » (the directory's two spellings).
 */
final readonly class SageBatchCandidate
{
    public function __construct(
        public int $copyId,
        public string $login,
        public string $displayName,
        public string $sortName,
    ) {
    }
}
