<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

/** A rubrique of a technical file (lot 13, § 4), pure: its number, the value as the file writes it, and the same said in plain words - one line of the file, one line of the preview. */
final readonly class NeodesLine
{
    public function __construct(public string $rubric, public string $written, public string $plain)
    {
    }

    /** « Date de début du contrat ». */
    public function name(): string
    {
        return NeodesRubrics::name($this->rubric);
    }

    /** The line of the file, without its end: « S21.G00.40.001,'01042026' ». */
    public function text(): string
    {
        return $this->rubric.",'".$this->written."'";
    }
}
