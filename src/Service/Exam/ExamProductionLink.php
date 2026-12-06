<?php

declare(strict_types=1);

namespace App\Service\Exam;

/**
 * One PDF of a candidate's dossier a hand-in may gather (lot 6, step 6.1e): the screen's own route,
 * asked at its default window - nothing is computed afresh for the exam.
 */
final readonly class ExamProductionLink
{
    /** @param array<string, string|int> $parameters */
    public function __construct(public string $label, public string $route, public array $parameters)
    {
    }
}
