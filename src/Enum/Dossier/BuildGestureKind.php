<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

/**
 * The closed catalogue of the gestures a mission's answer key is played with (conception § 17.3.5), each through the
 * door its screen uses (AnswerGestures). A gesture more is a development step.
 */
enum BuildGestureKind: string
{
    case ProcessPieces = 'process_pieces';
    case Vat = 'vat';
    case Dotations = 'dotations';
    case Inventory = 'inventory';
    case CorporateTax = 'corporate_tax';
    case Validate = 'validate';
    case Close = 'close';
    case Hire = 'hire';
    case Terms = 'terms';
    case Exit = 'exit';
    case PayrollMonth = 'payroll_month';
    case CostStudy = 'cost_study';
    case Queries = 'queries';
}
