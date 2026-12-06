<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\SqlLab\SqlQuery;
use App\Enum\Exam\ExamProduction;

/**
 * What the session expects of one production in one candidate's dossier (lot 6, step 6.1e): the PDFs the
 * dossier already prints for it, or - for the saved SQL queries - the queries with their kept result.
 */
final readonly class ExamProductionGroup
{
    /**
     * @param list<ExamProductionLink> $links
     * @param list<SqlQuery>           $queries
     */
    public function __construct(public ExamProduction $production, public array $links, public array $queries = [])
    {
    }
}
