<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

/**
 * The stable codes of a refused chunk (conception § 17.4.3), each documented in the « Refus » part of
 * DossierFormatCatalog (a test holds them together), by family in the order BuildValidator plays them: the shape
 * (`shape.*`, the document reader), the order and the perimeter (`order.*`, `scope.*`), the references (`ref.*`) and
 * the fictitious identifiers (`fiction.*`), the accounting coherence (`accounting.*`, `vat.*`, and `door.*` when a door of
 * the screens, played at blank, refuses), the payroll (`payroll.*`, played by the engine in memory) and the missions
 * (`mission.*`).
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

    case OutOfOrder = 'order.out_of_order';
    case NoPayroll = 'order.no_payroll';
    case Exercises = 'order.exercises';
    case DossierDate = 'order.dossier_date';
    case PeriodStart = 'order.period_start';
    case PeriodReversed = 'order.period_reversed';
    case PeriodEnd = 'order.period_end';
    case BeyondDossierDate = 'order.beyond_dossier_date';
    case OutsidePeriod = 'order.outside_period';
    case OutsideExercise = 'order.outside_exercise';
    case OpeningDate = 'order.opening_date';
    case PayrollMonths = 'order.payroll_months';
    case UnbookedReconciled = 'order.unbooked_reconciled';

    case LegalForm = 'scope.legal_form';
    case TaxRegime = 'scope.tax_regime';
    case VatRegime = 'scope.vat_regime';
    case Agreement = 'scope.agreement';
    case RegulatoryYear = 'scope.regulatory_year';
    case BuildLimit = 'scope.build_limit';

    case Duplicate = 'ref.duplicate';
    case AccountUnknown = 'ref.account_unknown';
    case JournalUnknown = 'ref.journal_unknown';
    case BankUnknown = 'ref.bank_unknown';
    case ThirdPartyUnknown = 'ref.third_party_unknown';
    case ArticleUnknown = 'ref.article_unknown';
    case EmployeeUnknown = 'ref.employee_unknown';
    case AssetUnknown = 'ref.asset_unknown';
    case InvoiceUnknown = 'ref.invoice_unknown';
    case LevelUnknown = 'ref.level_unknown';
    case PayrollItemUnknown = 'ref.payroll_item_unknown';
    case ActivityUnknown = 'ref.activity_unknown';
    case AnalyticsUnknown = 'ref.analytics_unknown';

    case Siren = 'fiction.siren';
    case Siret = 'fiction.siret';
    case Iban = 'fiction.iban';
    case Nir = 'fiction.nir';
    case VatNumber = 'fiction.vat';
    case Email = 'fiction.email';
    case Phone = 'fiction.phone';
    case Body = 'fiction.body';

    case BalancingAccount = 'accounting.balancing_account';
    case AccountClass = 'accounting.account_class';
    case EntryUnbalanced = 'accounting.entry_unbalanced';
    case EntryComputed = 'accounting.entry_computed';
    case VatRateUnknown = 'vat.rate_unknown';
    case VatCategory = 'vat.category';
    case InvoiceSettled = 'accounting.invoice_settled';
    case BeyondDue = 'accounting.beyond_due';
    case StockNegative = 'accounting.stock_negative';
    case CashNegative = 'accounting.cash_negative';
    case AssetNotInService = 'accounting.asset_not_in_service';
    case AfterExercise = 'accounting.after_exercise';
    case Allocation = 'accounting.allocation';
    case Discount = 'accounting.discount';
    case NoAdvance = 'accounting.no_advance';
    case NotComputed = 'accounting.not_computed';
    case DoorThirdParty = 'door.third_party';
    case DoorArticle = 'door.article';
    case DoorFixedAsset = 'door.fixed_asset';
    case DoorSubscription = 'door.subscription';
    case DoorInvoice = 'door.invoice';
    case DoorStock = 'door.stock';
    case DoorOpening = 'door.opening';

    case PayrollSettings = 'payroll.settings';
    case PayrollEmployee = 'payroll.employee';
    case PayrollExit = 'payroll.exit';
    case NotEmployed = 'payroll.not_employed';
    case PayrollCard = 'payroll.card';
    case PayrollCalculation = 'payroll.calculation';
    case PayrollControls = 'payroll.controls';
    case PayrollIntendedFault = 'payroll.intended_fault';

    case MissionDate = 'mission.date';
    case MissionPieceDate = 'mission.piece_date';
    case TaskDuplicate = 'mission.task_duplicate';
    case MissionGesture = 'mission.gesture';
    case ErrorTarget = 'mission.error_target';
    case Marker = 'mission.marker';
    case MissionQuery = 'mission.query';
    case IntendedFaultUnknown = 'mission.intended_fault';
}
