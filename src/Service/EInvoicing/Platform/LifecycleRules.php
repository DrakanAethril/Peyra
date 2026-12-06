<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;

/**
 * Whether the simulated platform accepts a status on an invoice (lot 6, step 6.3d, pure), by the table
 * of `config/einvoicing/lifecycle.yaml` (LifecycleTable):
 *
 * - a deposit gives 200 Déposée or 213 Rejetée, once, as the invoice's first status;
 * - 201, 202 and 203 follow 200 in that order (the platform sets them itself);
 * - every other status follows one of the statuses its row names - read against the last status posted
 *   other than 212 Encaissée, which records a payment beside the processing and may repeat;
 * - nothing follows 210 Refusée nor 213 Rejetée;
 * - 212 Encaissée carries the amounts collected by VAT rate: each positive, of a rate the invoice
 *   bears, and the sum collected so far at that rate never above the invoice's total including tax at
 *   that rate.
 *
 * A status refused is a PortalFault: REJ_INC (the coherence of the statuses), REJ_ENCAISSEMENT (the
 * amounts collected), REJ_RG (212 on an invoice whose VAT is due on the debit, step 6.3e), the codes of the public portal's table of status rejections.
 */
final class LifecycleRules
{
    /**
     * @param list<LifecycleStatus> $posted the invoice's statuses, in the order they were posted
     */
    public static function refusal(LifecycleTable $table, array $posted, LifecycleStatus $next): ?PortalFault
    {
        if ([] === $posted) {
            return \in_array($next, $table->initial, true) ? null : self::incoherent(\sprintf('Le statut « %s » ne peut pas être le premier : une facture commence par son dépôt (%s).', $next->label(), self::names($table->initial)));
        }
        foreach ($posted as $status) {
            if (\in_array($status, $table->terminal, true)) {
                return self::incoherent(\sprintf('La facture est %s : elle n’accepte plus aucun statut.', mb_strtolower($status->label())));
            }
        }
        if (\in_array($next, $table->initial, true)) {
            return self::incoherent('La facture est déjà déposée : un dépôt ne se fait qu’une fois.');
        }
        $last = $posted[\count($posted) - 1];
        $chain = [LifecycleStatus::Deposited, ...$table->automatic];
        $position = array_search($next, $chain, true);
        if (false !== $position) {
            $before = $chain[$position - 1];

            return $before === $last ? null : self::incoherent(\sprintf('Le statut « %s » suit « %s », que la plateforme pose elle-même.', $next->label(), $before->label()));
        }
        $from = $table->allowed[$next->value] ?? null;
        if (null === $from) {
            return self::incoherent(\sprintf('Le statut « %s » ne se pose pas sur une facture déjà déposée.', $next->label()));
        }
        $reference = null;
        foreach (array_reverse($posted) as $status) {
            if (LifecycleStatus::Collected !== $status) {
                $reference = $status;
                break;
            }
        }

        return null !== $reference && \in_array($reference, $from, true) ? null : self::incoherent(\sprintf(
            'Le statut « %s » ne suit pas « %s » : il suit %s.',
            $next->label(),
            $reference?->label() ?? $last->label(),
            self::names($from),
        ));
    }

    /**
     * The amounts of a 212 Encaissée against the invoice's totals by rate.
     *
     * @param array<array-key, Money> $collected    this payment, VAT rate (« 20 », « 5.5 ») => amount collected
     * @param array<array-key, Money> $previous     what the earlier 212 statuses of the invoice collected, by rate
     * @param array<array-key, Money> $totalsByRate the invoice's total including tax, by rate
     */
    public static function collectionRefusal(array $collected, array $previous, array $totalsByRate): ?PortalFault
    {
        if ([] === $collected) {
            return self::collection('Un encaissement déclare au moins un montant, réparti par taux de TVA.');
        }
        foreach ($collected as $rate => $amount) {
            $rate = (string) $rate;
            if (!$amount->isPositive()) {
                return self::collection(\sprintf('Le montant encaissé au taux de %s %% est nul ou négatif.', self::rate($rate)));
            }
            $total = $totalsByRate[$rate] ?? null;
            if (null === $total) {
                return self::collection(\sprintf('La facture ne porte pas de TVA au taux de %s %%.', self::rate($rate)));
            }
            $sum = ($previous[$rate] ?? Money::zero())->plus($amount);
            if ($sum->compareTo($total) > 0) {
                return self::collection(\sprintf('Au taux de %s %%, %s encaissés en tout dépassent les %s TTC de la facture.', self::rate($rate), FrenchFormat::amount($sum), FrenchFormat::amount($total)));
            }
        }

        return null;
    }

    /**
     * 212 Encaissée is declared only for an invoice whose VAT is due on receipt (FAQ 10.1, step 6.3e): never on
     * one whose VAT is due on the debit - the supplier opted for the debits, or delivered goods.
     */
    public static function onReceiptsRefusal(bool $vatOnReceipts): ?PortalFault
    {
        return $vatOnReceipts ? null : new PortalFault(
            'REJ_RG',
            'La TVA de cette facture est exigible sur les débits : son encaissement ne se déclare pas.',
            'Le statut « Encaissée » transmet les données de paiement des seules opérations dont la TVA est exigible à l’encaissement (prestations de services sans option pour les débits) ; pour les autres, la TVA est déclarée à la facturation.',
        );
    }

    private static function incoherent(string $motive): PortalFault
    {
        return new PortalFault('REJ_INC', $motive, 'La plateforme suit le cycle de vie de chaque facture : un statut n’est accepté qu’après ceux qui le précèdent, et une facture refusée ou rejetée n’en reçoit plus.');
    }

    private static function collection(string $motive): PortalFault
    {
        return new PortalFault('REJ_ENCAISSEMENT', $motive, 'Le statut « Encaissée » transmet le montant payé réparti par taux de TVA : la somme des encaissements d’un taux ne dépasse jamais le TTC de la facture à ce taux.');
    }

    /** @param list<LifecycleStatus> $statuses */
    private static function names(array $statuses): string
    {
        return implode(' ou ', array_map(static fn (LifecycleStatus $status): string => \sprintf('« %s »', $status->label()), $statuses));
    }

    private static function rate(string $rate): string
    {
        return str_replace('.', ',', $rate);
    }
}
