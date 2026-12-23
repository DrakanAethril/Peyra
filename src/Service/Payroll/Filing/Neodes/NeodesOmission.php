<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

/** What a technical file does not carry (lot 13, § 4.2), pure: in plain words, the numbers of the rubriques or blocks, and for whom when it is not for everybody. */
final readonly class NeodesOmission
{
    /**
     * @param non-empty-list<string> $rubrics
     * @param list<string>           $names   the employees, empty when it does not depend on them
     */
    public function __construct(public string $text, public array $rubrics, public array $names = [])
    {
    }
}
