<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Entity\Dossier\Exercise;
use App\Entity\Tax\CorporateTaxReturn;

/**
 * The corporate tax of an exercise as the screens read it (step 3.7a): the forms and figures of its
 * millésime, what the books say line by line, the values declared - read from the books at level G
 * for the lines Peyra reads, typed otherwise -, the 2058-A, B and C completed from them, the tax, the
 * instalments of the exercise and the taxes of reference they come from.
 */
final readonly class CorporateTaxWorkbench
{
    /**
     * @param array<string, TaxBookReading> $books    code => what the books say
     * @param array<string, int>            $declared code => whole euros, the lines the result is worked out on
     * @param array<string, string>         $notes    code => justification
     * @param list<TaxInstalment>           $instalments
     */
    public function __construct(
        public Exercise $exercise,
        public CorporateTaxForms $forms,
        public CorporateTaxRules $rules,
        public ?CorporateTaxReturn $return,
        public bool $prefilled,
        public array $books,
        public array $declared,
        public array $notes,
        public int $carriedForward,
        public bool $carriedFromPrevious,
        public bool $smeCapital,
        public int $turnover,
        public TaxResult $result,
        public CorporateTaxComputation $tax,
        public ?int $reference,
        public ?int $referenceBefore,
        public bool $referenceFromPrevious,
        public array $instalments,
    ) {
    }

    /** Whether the line's value is read in the books here rather than typed. */
    public function isPrefilled(TaxFormLine $line): bool
    {
        return $this->prefilled && $line->isReadFromBooks();
    }

    /** Whether the person types the line (a sub-total never is; a line read in the books is at G). */
    public function isTyped(TaxFormLine $line): bool
    {
        return !$line->isSubtotal() && !$this->isPrefilled($line);
    }

    /**
     * The lines read in the books whose declared value differs from them, by code: the gap in whole
     * euros (declared minus books).
     *
     * @return array<string, int>
     */
    public function gaps(): array
    {
        $gaps = [];
        foreach ([...$this->forms->resultLines(), ...$this->forms->allocationLines()] as $line) {
            $book = $this->books[$line->code] ?? null;
            if (null !== $book && !$this->isPrefilled($line)) {
                $gap = ($this->declared[$line->code] ?? 0) - $book->euros();
                if (0 !== $gap) {
                    $gaps[$line->code] = $gap;
                }
            }
        }

        return $gaps;
    }

}
