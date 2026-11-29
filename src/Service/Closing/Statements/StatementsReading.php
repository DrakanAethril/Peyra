<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Entity\Dossier\Exercise;

/**
 * The financial statements of a dossier as the screens and the PDF read them (step 3.6): the exercise
 * of the dossier's date, drawn up on that date (or on the exercise's end once past), the previous
 * exercise when it carries entries, the statements and the annexe's tables read from the books.
 * `unavailable` says why there are none: no exercise holds the date, or the chart has no statements.
 */
final readonly class StatementsReading
{
    /**
     * @param list<TableRow> $provisions
     * @param list<TableRow> $receivables
     * @param list<TableRow> $debts
     */
    public function __construct(
        public ?string $unavailable,
        public ?Exercise $exercise = null,
        public ?\DateTimeImmutable $at = null,
        public ?Exercise $previousExercise = null,
        public ?StatementsReport $report = null,
        public array $provisions = [],
        public array $receivables = [],
        public array $debts = [],
    ) {
    }

    /** @phpstan-assert-if-true !null $this->exercise @phpstan-assert-if-true !null $this->at @phpstan-assert-if-true !null $this->report */
    public function isAvailable(): bool
    {
        return null === $this->unavailable && null !== $this->exercise && null !== $this->at && null !== $this->report;
    }

    public function report(): StatementsReport
    {
        return $this->report ?? throw new \LogicException('No statements: '.$this->unavailable);
    }

    public function exercise(): Exercise
    {
        return $this->exercise ?? throw new \LogicException('No statements: '.$this->unavailable);
    }

    public function at(): \DateTimeImmutable
    {
        return $this->at ?? throw new \LogicException('No statements: '.$this->unavailable);
    }
}
