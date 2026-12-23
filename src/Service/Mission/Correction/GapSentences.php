<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Document\SlipNature;
use App\Enum\Mission\EInvoicingGapType;
use App\Enum\Mission\GapType;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * A gap in words (step 2.11b): the line of « Lecture de l'écart », of the view by error (« 607000 au
 * lieu de 601000 ») and of what a student reads once the correction is published - the gap, never
 * the rest of the answer key. Pure.
 */
final class GapSentences
{
    /** @param string $piece the pièce of the expected entry (empty for an entry in excess) */
    public static function entry(Gap $gap, string $piece): string
    {
        $on = '' === $piece ? '' : $piece.' : ';
        $account = $gap->account.(null === $gap->thirdParty ? '' : ' ('.$gap->thirdParty.')');

        return match ($gap->type) {
            GapType::MissingEntry => 'Écriture manquante'.('' === $piece ? '' : ' : pièce '.$piece),
            GapType::ExtraEntry => 'Écriture en trop'.('' === $piece ? '' : ' : pièce '.$piece),
            GapType::Journal => $on.'journal '.$gap->found.' au lieu de '.$gap->expected,
            GapType::Date => $on.'date '.self::day($gap->found).' au lieu du '.self::day($gap->expected),
            GapType::Account => $on.'compte '.$gap->found.' au lieu de '.$gap->expected,
            GapType::ThirdParty => $on.'tiers '.($gap->found ?? 'absent').' au lieu de '.($gap->expected ?? 'aucun').' sur '.$gap->account,
            GapType::Amount => $on.'montant '.self::amount($gap->found).' au lieu de '.self::amount($gap->expected).' sur '.$account,
            GapType::Side => $on.'sens inversé sur '.$account,
            GapType::MissingLine => $on.'ligne '.$account.' absente',
            GapType::ExtraLine => $on.'ligne '.$account.' en trop',
        };
    }

    /** A gap of the electronic invoicing (step 6.3j2): the invoice or the period, its line, then what differs. */
    public static function einvoicing(EInvoicingGap $gap): string
    {
        $on = $gap->subject.' : '.(null === $gap->line ? '' : $gap->line.', ');

        return $on.match ($gap->type) {
            EInvoicingGapType::NotDeposited => 'facture non déposée sur la plateforme',
            EInvoicingGapType::ExtraDeposit => 'déposée sur la plateforme sans l’être dans le corrigé',
            EInvoicingGapType::Rejected => 'rejetée par la plateforme ('.$gap->found.')',
            EInvoicingGapType::NotCancelled => 'refusée ou rejetée, sans avoir d’annulation',
            EInvoicingGapType::NotCompleted => 'facture suspendue, sans statut « Complétée »',
            EInvoicingGapType::NotCollected => 'statut « Encaissée » non transmis ('.$gap->expected.')',
            EInvoicingGapType::ExtraCollection => 'statut « Encaissée » transmis sans l’être dans le corrigé ('.$gap->found.')',
            EInvoicingGapType::AnswerMissing => 'aucune réponse de l’acheteur au lieu de '.$gap->expected,
            EInvoicingGapType::AnswerDiffers => $gap->found.' au lieu de '.$gap->expected,
            EInvoicingGapType::ReasonDiffers => 'refusée, '.$gap->found.' au lieu de '.$gap->expected,
            EInvoicingGapType::PeriodNotFiled => 'e-reporting non déposé ('.$gap->expected.')',
            EInvoicingGapType::PeriodLate => 'déposé le '.$gap->found.' après l’échéance du '.$gap->expected,
            EInvoicingGapType::Amount => $gap->found.' au lieu de '.$gap->expected,
            EInvoicingGapType::Category => 'catégorie '.$gap->found.' au lieu de '.$gap->expected,
            EInvoicingGapType::Day => 'jour '.$gap->found.' au lieu du '.$gap->expected,
            EInvoicingGapType::MissingLine => 'ligne absente ('.$gap->expected.')',
            EInvoicingGapType::ExtraLine => 'ligne en trop ('.$gap->found.')',
        };
    }

    public static function piece(PieceGap $gap): string
    {
        return $gap->number.' : '.mb_strtolower($gap->type->label());
    }

    /** An error to find on a pièce that was not found. */
    public static function missed(PieceFinding $finding): string
    {
        return $finding->number.' : '.match ($finding->kind) {
            PieceFinding::SLIP => 'erreur glissée non repérée'.(null === $finding->nature ? '' : ' ('.mb_strtolower(SlipNature::tryFrom($finding->nature)?->label() ?? $finding->nature).')'),
            PieceFinding::DUPLICATE => 'doublon non repéré',
            default => 'anomalie du document non signalée',
        };
    }

    public static function missedSignature(PieceFinding $finding): string
    {
        return 'missed|'.$finding->kind.'|'.($finding->target ?? '').'|'.EntryComparator::piece($finding->number);
    }

    private static function amount(?string $net): string
    {
        $cents = (int) $net;

        return FrenchFormat::amount(Money::cents(abs($cents))).($cents >= 0 ? ' D' : ' C');
    }

    private static function day(?string $day): string
    {
        $date = null === $day ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return false === $date ? (string) $day : $date->format('d/m/Y');
    }
}
