<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * The correspondence of a chart's posts with the cases of the tax return (step 3.7b): an account of a
 * post goes to the case that names it by the longest number, else to the case that takes the post
 * without naming accounts - each column (gross, depreciation) apart. `rounding` names the cases that
 * receive what rounding each case to the euro leaves (LiasseFeed); `annex` what feeds the annexed tables
 * (step 3.7c). Pure.
 */
final readonly class LiasseMapping
{
    public const array ROUNDING = ['products', 'charges', 'assets', 'liabilities'];

    /**
     * @param array<string, string> $rounding role (ROUNDING) => case
     * @param list<LiasseSource>    $sources
     */
    public function __construct(
        public string $chart,
        public string $forms,
        public bool $verified,
        public ?string $note,
        public array $rounding,
        public array $sources,
        public ?LiasseAnnexMapping $annex = null,
    ) {
    }

    /** The case an account of a post goes to; null when the correspondence has none (a fault LiasseMappingsTest catches). */
    public function caseFor(string $post, bool $depreciation, string $number): ?string
    {
        $best = null;
        $length = 0;
        $rest = null;
        foreach ($this->sources as $source) {
            if ($source->depreciation !== $depreciation || !\in_array($post, $source->posts, true)) {
                continue;
            }
            if ([] === $source->accounts) {
                $rest ??= $source->case;
                continue;
            }
            foreach ($source->accounts as $prefix) {
                if ('' !== $number && str_starts_with($number, $prefix) && \strlen($prefix) > $length) {
                    $best = $source->case;
                    $length = \strlen($prefix);
                }
            }
        }

        return $best ?? $rest;
    }

    public function source(string $case): ?LiasseSource
    {
        foreach ($this->sources as $source) {
            if ($source->case === $case) {
                return $source;
            }
        }

        return null;
    }

    public function roundingCase(string $role): string
    {
        return $this->rounding[$role] ?? throw new \LogicException(\sprintf('No rounding case « %s ».', $role));
    }
}
