<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Service\Dossier\Build\Format\BuildDocument;

/** What BuildValidator answers: the chunk read and accepted, or its refusal - never both. */
final readonly class BuildValidation
{
    private function __construct(public ?BuildDocument $document, public ?BuildRefusal $refusal)
    {
    }

    public static function accepted(BuildDocument $document): self
    {
        return new self($document, null);
    }

    public static function refused(BuildRefusal $refusal): self
    {
        return new self(null, $refusal);
    }

    public function isAccepted(): bool
    {
        return null !== $this->document;
    }
}
