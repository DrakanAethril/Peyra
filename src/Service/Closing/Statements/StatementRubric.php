<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/**
 * A rubric of a statement (« Actif immobilisé (III) », « Produits d'exploitation (I) »): its roman code,
 * its heading and the label of its total; a rubric of one post (« Capital souscrit non appelé (I) ») has
 * neither.
 */
final readonly class StatementRubric
{
    public function __construct(
        public string $code,
        public ?string $label,
        public ?string $total,
    ) {
    }
}
