<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/** A convention's file read and checked whole by AgreementFile: its header, categories, grid and clauses. */
final readonly class AgreementDefinition
{
    /**
     * @param list<AgreementCategory>  $categories
     * @param list<AgreementLevel>     $levels
     * @param list<AgreementFileEntry> $entries
     */
    public function __construct(
        public string $idcc,
        public string $title,
        public string $shortTitle,
        public ?\DateTimeImmutable $signedOn,
        public string $legifrance,
        public \DateTimeImmutable $consultedOn,
        public string $scope,
        public ?string $scopeSource,
        public bool $scopeVerified,
        public array $categories,
        public array $levels,
        public array $entries,
    ) {
    }
}
