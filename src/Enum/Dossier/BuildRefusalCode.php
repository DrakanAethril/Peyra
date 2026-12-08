<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

/**
 * The stable codes of a refused chunk (conception § 17.4.3), each documented in the « Refus » part of
 * DossierFormatCatalog (a test holds them together). Step 10.2 brings the family « Forme », the one the document reader
 * holds; the validator's families (order, references, fiction, accounting, payroll, missions) add theirs.
 */
enum BuildRefusalCode: string
{
    case Json = 'shape.json';
    case TooLarge = 'shape.too_large';
    case NotObject = 'shape.not_object';
    case FormatUnknown = 'shape.format_unknown';
    case VersionUnknown = 'shape.version_unknown';
    case ChunkUnknown = 'shape.chunk_unknown';
    case MissingKey = 'shape.missing_key';
    case UnknownKey = 'shape.unknown_key';
    case ComputedKey = 'shape.computed_key';
    case ComputedAccount = 'shape.computed_account';
    case Type = 'shape.type';
    case EmptyText = 'shape.empty_text';
    case TooLong = 'shape.too_long';
    case TooMany = 'shape.too_many';
    case AmountNotText = 'shape.amount_not_text';
    case AmountFormat = 'shape.amount_format';
    case NumberNotText = 'shape.number_not_text';
    case NumberFormat = 'shape.number_format';
    case DateFormat = 'shape.date_format';
    case MonthFormat = 'shape.month_format';
    case AccountFormat = 'shape.account_format';
    case CodeFormat = 'shape.code_format';
    case Choice = 'shape.choice';
    case IntegerRange = 'shape.integer_range';
    case PeriodTooLong = 'shape.period_too_long';
}
