<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * What a gap between the answer key and a student's electronic invoicing is (lot 6, step 6.3j2): an invoice not
 * deposited, deposited beyond the answer key, rejected by the platform or refused and never cancelled, a suspended one
 * not completed (209), a payment not declared (212) or declared beyond the answer key (step 12.2); a buyer's
 * answer missing, another answer, another motive of refusal; an e-reporting period not filed or filed late, and on
 * one of its lines the amount, the category or the day, a line missing or a line in excess.
 */
enum EInvoicingGapType: string
{
    case NotDeposited = 'not_deposited';
    case ExtraDeposit = 'extra_deposit';
    case Rejected = 'rejected';
    case NotCancelled = 'not_cancelled';
    case NotCompleted = 'not_completed';
    case NotCollected = 'not_collected';
    case ExtraCollection = 'extra_collection';
    case AnswerMissing = 'answer_missing';
    case AnswerDiffers = 'answer_differs';
    case ReasonDiffers = 'reason_differs';
    case PeriodNotFiled = 'period_not_filed';
    case PeriodLate = 'period_late';
    case Amount = 'amount';
    case Category = 'category';
    case Day = 'day';
    case MissingLine = 'missing_line';
    case ExtraLine = 'extra_line';

    public function label(): string
    {
        return match ($this) {
            self::NotDeposited => 'Non déposée',
            self::ExtraDeposit => 'Déposée en plus',
            self::Rejected => 'Rejetée',
            self::NotCancelled => 'Non annulée',
            self::NotCompleted => 'Non complétée',
            self::NotCollected => 'Encaissement non déclaré',
            self::ExtraCollection => 'Encaissement en trop',
            self::AnswerMissing => 'Sans réponse',
            self::AnswerDiffers => 'Autre statut',
            self::ReasonDiffers => 'Autre motif',
            self::PeriodNotFiled => 'Non déposée',
            self::PeriodLate => 'En retard',
            self::Amount => 'Montant',
            self::Category => 'Catégorie',
            self::Day => 'Jour',
            self::MissingLine => 'Ligne manquante',
            self::ExtraLine => 'Ligne en trop',
        };
    }
}
