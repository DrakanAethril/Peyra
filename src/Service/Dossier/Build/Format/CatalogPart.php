<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

/**
 * The parts of DossierFormatCatalog (conception § 17.3.8 and § 17.13.3), in the order `format_guide` with `all` renders
 * them: the principles, one part per chunk, the natures of operation, the gestures, what Peyra computes, the refusals,
 * and the classes (what the connector reads of them). The value is the `part` argument of `format_guide`.
 */
enum CatalogPart: string
{
    case Principles = 'principes';
    case Company = 'societe';
    case Opening = 'ouverture';
    case Scenario = 'scenario';
    case Operations = 'operations';
    case Payroll = 'paie';
    case Missions = 'missions';
    case OperationKinds = 'operation_kinds';
    case Gestures = 'gestures';
    case Computed = 'computed';
    case Refusals = 'refusals';
    case Classes = 'classes';
}
