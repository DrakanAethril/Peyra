<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;

/**
 * What the simulated platform checks of a transmission of transactions or of payments (lot 6, steps 6.3h and
 * 6.3i, pure; specifications externes v3.2, § 3.7.10), one motive per code, every finding named:
 *
 * - REJ_PER: transmitted before the period is over;
 * - REJ_UNI: the period was already transmitted and accepted;
 * - REJ_SEMAN: a datum that must be there is not - the declarant's SIREN (nine digits), an international
 *   invoice's foreign party identifier or category, an international payment's foreign party identifier;
 * - REJ_COH: a line whose VAT does not fall on its base times its rate - to the cent for an invoice's rate, to a
 *   cent per document for a day's B2C aggregate (each document rounds its VAT once per rate) -, or an international
 *   payment that receives, at a rate, more than the invoice's total at that rate.
 *
 * What a rejection does depends on the level, decided by the caller (Assistance::previewsPlatformRejections()).
 */
final class EReportingControls
{
    private const array EXPLANATIONS = [
        'REJ_PER' => 'Les données d’une période se transmettent une fois la période terminée : la plateforme rejette une transmission datée d’un jour de la période ou d’avant.',
        'REJ_UNI' => 'Une période ne se transmet qu’une fois : une fois la transmission déposée, la période est close pour l’e-reporting.',
        'REJ_SEMAN' => 'Une transmission porte le SIREN du déclarant ; une opération avec un professionnel établi hors de France porte l’identifiant de ce professionnel (son numéro de TVA, ou d’immatriculation dans son pays) et, pour une transaction, la catégorie de l’opération : livraison de biens, prestation de services, ou les deux.',
        'REJ_COH' => 'La plateforme refait la TVA de chaque ligne, base multipliée par le taux : un écart de plus d’un centime par document la rend incohérente. Un encaissement ne dépasse pas, à un taux, le total TTC de la facture à ce taux.',
    ];

    /**
     * @param ?string               $filed   the number of the period's transmission already accepted; null when none
     * @param array<string, string> $reasons the motives of a rejection, code => label
     *
     * @return list<PortalFault>
     */
    public static function check(EReportingContent $content, EReportingPeriod $period, \DateTimeImmutable $on, ?string $filed, array $reasons): array
    {
        $found = [];
        if ($on <= $period->end) {
            $found['REJ_PER'][] = \sprintf('la période %s se transmet à partir du %s', $period->span(), FrenchFormat::date($period->end->modify('+1 day')));
        }
        if (null !== $filed) {
            $found['REJ_UNI'][] = \sprintf('la période est déjà transmise (%s)', $filed);
        }
        if (1 !== preg_match('/^\d{9}$/', $content->siren)) {
            $found['REJ_SEMAN'][] = 'le SIREN du déclarant est absent ou n’a pas neuf chiffres (fiche Société)';
        }
        foreach ($content->international as $line) {
            if (null === $line->partyId) {
                $found['REJ_SEMAN'][] = \sprintf('identifiant de %s absent (%s, fiche du tiers)', $line->party, $line->number);
            }
            if (null === $line->category) {
                $found['REJ_SEMAN'][] = \sprintf('catégorie de l’opération absente (%s)', $line->number);
            }
            foreach ($line->byRate as $rate) {
                if (!self::coherent($rate, 1)) {
                    $found['REJ_COH'][] = \sprintf('%s au taux de %s %% : TVA %s pour une base de %s', $line->number, str_replace('.', ',', $rate->rate), FrenchFormat::amount($rate->vat), FrenchFormat::amount($rate->base));
                }
            }
        }
        foreach ($content->internationalPayments as $line) {
            if (null === $line->partyId) {
                $found['REJ_SEMAN'][] = \sprintf('identifiant de %s absent (encaissement de %s, fiche du tiers)', $line->party, $line->number);
            }
            foreach ($line->byRate as $rate => $amount) {
                $total = $line->totals[(string) $rate] ?? null;
                if (null === $total || $amount->compareTo($total) > 0) {
                    $found['REJ_COH'][] = \sprintf('%s au taux de %s %% : %s encaissés pour un total de %s', $line->number, str_replace('.', ',', (string) $rate), FrenchFormat::amount($amount), FrenchFormat::amount($total ?? Money::zero()));
                }
            }
        }
        foreach ($content->b2c as $line) {
            if (!self::coherent(new VatLine($line->rate, $line->base, $line->vat), max(1, \count($line->sources)))) {
                $found['REJ_COH'][] = \sprintf('%s, %s au taux de %s %% : TVA %s pour une base de %s', FrenchFormat::date($line->day), $line->category, str_replace('.', ',', $line->rate), FrenchFormat::amount($line->vat), FrenchFormat::amount($line->base));
            }
        }
        $faults = [];
        foreach (['REJ_PER', 'REJ_UNI', 'REJ_SEMAN', 'REJ_COH'] as $code) {
            if (isset($found[$code])) {
                $label = $reasons[$code] ?? throw new \LogicException(\sprintf('The motive %s is not in config/einvoicing/ereporting.yaml.', $code));
                $faults[] = new PortalFault($code, \sprintf('%s : %s.', $label, implode(' ; ', $found[$code])), self::EXPLANATIONS[$code]);
            }
        }

        return $faults;
    }

    /** The VAT falls on the base times the rate within so many cents. */
    public static function coherent(VatLine $line, int $cents): bool
    {
        return abs($line->vat->cents - EReportingTransactions::vatOf($line->base->cents, $line->rate)) <= $cents;
    }
}
