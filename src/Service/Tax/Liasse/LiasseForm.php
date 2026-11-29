<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/** A form of the tax return (2050 to 2053): its number, its title, its sections and the roles of its cases. */
final readonly class LiasseForm
{
    /**
     * @param list<LiasseSection>   $sections
     * @param array<string, string> $roles role => case
     */
    public function __construct(
        public string $key,
        public string $form,
        public string $title,
        public array $sections,
        public array $roles,
    ) {
    }

    /** @return list<LiasseLine> */
    public function lines(): array
    {
        return array_merge(...array_map(static fn (LiasseSection $section): array => $section->lines, $this->sections));
    }
}
