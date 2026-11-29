<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * What ManagementAnalysis works out: the PCG balances, the retreated ones, the CAF both ways (each
 * line signed as it counts), the sharing of the value added. `gap`: the financial statements' own gap
 * (an account with no post), zero when they balance.
 */
final readonly class ManagementResult
{
    /**
     * @param list<AnalysisLine>    $sig
     * @param list<RetreatedLine>   $retreated
     * @param list<AnalysisLine>    $subtractive
     * @param list<AnalysisLine>    $additive
     * @param list<ValueAddedShare> $sharing
     */
    public function __construct(
        public array $sig,
        public array $retreated,
        public array $subtractive,
        public Money $cafFromEbe,
        public array $additive,
        public Money $cafFromResult,
        public Money $valueAdded,
        public array $sharing,
        public Money $gap,
    ) {
    }

    /** Both methods give the same CAF: the analysis's own check. */
    public function cafAgrees(): bool
    {
        return $this->cafFromEbe->equals($this->cafFromResult);
    }

    /**
     * The figures a student fills at « Aucun filet », by cell; a percentage in hundredths.
     *
     * @return array<string, Money>
     */
    public function cells(): array
    {
        $cells = [];
        foreach ($this->sig as $line) {
            if (null !== $line->cell) {
                $cells[$line->cell] = $line->amount;
            }
        }
        foreach ($this->retreated as $line) {
            if (null !== $line->cell) {
                $cells[$line->cell] = $line->retreated;
            }
        }
        $cells['caf.subtractive'] = $this->cafFromEbe;
        $cells['caf.additive'] = $this->cafFromResult;
        foreach ($this->sharing as $share) {
            $cells['va.'.$share->key] = $share->amount;
            if (null !== $share->percent) {
                $cells['va.'.$share->key.'.share'] = Money::cents($share->percent->getUnscaledValue()->toInt());
            }
        }

        return $cells;
    }
}
