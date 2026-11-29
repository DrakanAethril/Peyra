<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Entity\Dossier\Exercise;
use App\Entity\Tax\LiasseFiling;
use App\Service\Tax\Corporate\CorporateTaxWorkbench;

/**
 * The tax return of an exercise as the screens read it (step 3.7b): its forms and their correspondence
 * with the chart, what the books feed each case with, what the person typed, the cases declared - fed
 * at G, B and A unless typed, typed at « Aucun filet », frozen once filed -, every case completed with
 * the 2058-A, B and C of the corporate tax and the 2065's frame C, and the coherence controls on them.
 */
final readonly class LiasseWorkbench
{
    public const string PREFIX_2065 = '2065-';

    /**
     * @param array<string, array{amount: int, note: string}> $typed    case => what the person typed
     * @param array<string, int>                              $declared case fed or typed => whole euros
     * @param array<string, int>                              $fed2065  role => whole euros, from the 2058-A and the tax
     * @param array<string, int>                              $values   every case of the return, completed
     * @param list<LiasseCheck>                               $checks
     */
    public function __construct(
        public Exercise $exercise,
        public CorporateTaxWorkbench $corporate,
        public LiasseForms $forms,
        public LiasseMapping $mapping,
        public LiasseFeed $feed,
        public bool $fed,
        public array $typed,
        public array $declared,
        public array $fed2065,
        public array $values,
        public array $checks,
        public ?LiasseFiling $filing,
    ) {
    }

    public static function key2065(string $role): string
    {
        return self::PREFIX_2065.$role;
    }

    public function value(string $code): int
    {
        return $this->values[$code] ?? 0;
    }

    public function isFiled(): bool
    {
        return null !== $this->filing;
    }

    public function note(string $code): string
    {
        return $this->filing?->getNotes()[$code] ?? $this->typed[$code]['note'] ?? '';
    }

    /** A line's justification: the first of its cases that has one. */
    public function lineNote(LiasseLine $line): string
    {
        foreach ($line->enteredCodes() as $code) {
            if ('' !== $this->note($code)) {
                return $this->note($code);
            }
        }

        return '';
    }

    /**
     * The cases declared otherwise than the books feed them, by code: the gap in whole euros (declared
     * minus books), the 2065's frame C included.
     *
     * @return array<string, int>
     */
    public function gaps(): array
    {
        $gaps = [];
        foreach ($this->forms->enteredCodes() as $code) {
            $gap = ($this->declared[$code] ?? 0) - ($this->feed->values[$code] ?? 0);
            if (0 !== $gap) {
                $gaps[$code] = $gap;
            }
        }
        foreach ($this->fed2065 as $role => $amount) {
            $gap = $this->value(self::key2065($role)) - $amount;
            if (0 !== $gap) {
                $gaps[self::key2065($role)] = $gap;
            }
        }

        return $gaps;
    }

    /** @return list<LiasseCheck> the controls that fail */
    public function failing(): array
    {
        return array_values(array_filter($this->checks, static fn (LiasseCheck $check): bool => !$check->holds()));
    }
}
