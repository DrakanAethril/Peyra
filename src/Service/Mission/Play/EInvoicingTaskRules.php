<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Enum\EInvoicing\LifecycleStatus;

/**
 * What a dossier says of the e-invoicing tasks a mission can tick (lot 6, step 6.3j1), pure over primitives
 * read by EInvoicingDetections. Each says « fait », never « juste » (design-ux.md A11): every thing awaiting the
 * gesture has had it, and there was at least one - the correction (step 6.3j2) says what was right.
 */
final class EInvoicingTaskRules
{
    /** The buyer's statuses that settle a received invoice: approved (in whole or in part), refused, disputed. */
    public const array ANSWERS = [LifecycleStatus::Approved, LifecycleStatus::PartlyApproved, LifecycleStatus::Disputed, LifecycleStatus::Refused];

    /**
     * Every invoice, credit note and deposit invoice validated since the dossier entered the issuing, to a
     * professional customer established in France (the platform's scope; never an internal cancellation credit
     * note), is deposited - and there is one. Nothing while the dossier's issuing date is unknown.
     *
     * @param list<array{date: string, individual: bool, country: string, deposited: bool}> $documents dates Y-m-d
     * @param ?string                                                                         $issuingFrom Y-m-d
     */
    public static function deposited(array $documents, ?string $issuingFrom): bool
    {
        if (null === $issuingFrom) {
            return false;
        }
        $inScope = array_filter($documents, static fn (array $one): bool => !$one['individual'] && \in_array($one['country'], ['', 'FR'], true) && $one['date'] >= $issuingFrom);

        return [] !== $inScope && [] === array_filter($inScope, static fn (array $one): bool => !$one['deposited']);
    }

    /**
     * Every invoice refused (210) or rejected (213) has its internal cancellation credit note validated - and one
     * was refused or rejected.
     *
     * @param list<array{closed: bool, cancelled: bool}> $invoices the invoices issued on the platform
     */
    public static function cancelled(array $invoices): bool
    {
        $closed = array_filter($invoices, static fn (array $one): bool => $one['closed']);

        return [] !== $closed && [] === array_filter($closed, static fn (array $one): bool => !$one['cancelled']);
    }

    /**
     * A collection was declared (212), and no invoice whose VAT is due on receipt - neither refused nor rejected -
     * holds payments beyond what its 212 declared.
     *
     * @param list<array{closed: bool, onReceipts: bool, allocated: int, declared: int}> $invoices cents
     */
    public static function collected(array $invoices): bool
    {
        $declared = array_filter($invoices, static fn (array $one): bool => $one['declared'] > 0);
        $left = array_filter($invoices, static fn (array $one): bool => $one['onReceipts'] && !$one['closed'] && $one['allocated'] > $one['declared']);

        return [] !== $declared && [] === $left;
    }

    /**
     * Every invoice the platform received for the dossier carries the buyer's answer - approved, refused or
     * disputed - and there is one.
     *
     * @param list<list<int>> $received the status codes of each received invoice
     */
    public static function answered(array $received): bool
    {
        $answers = array_map(static fn (LifecycleStatus $one): int => $one->value, self::ANSWERS);

        return [] !== $received && [] === array_filter($received, static fn (array $codes): bool => [] === array_intersect($codes, $answers));
    }

    /**
     * An e-reporting was filed and accepted (300), every period a filing was rejected for (301) was filed again and
     * accepted, and no period over at the dossier's date still waits with operations to transmit (step 9B.10b): the
     * transmissions a copy inherits from its template do not do the work of the mission.
     *
     * @param list<array{period: string, accepted: bool}> $filings `period` names the kind and the period's start
     * @param bool                                        $awaiting a period with operations is over and not transmitted
     */
    public static function filed(array $filings, bool $awaiting): bool
    {
        $accepted = [];
        foreach ($filings as $one) {
            if ($one['accepted']) {
                $accepted[$one['period']] = true;
            }
        }
        foreach ($filings as $one) {
            if (!isset($accepted[$one['period']])) {
                return false;
            }
        }

        return [] !== $accepted && !$awaiting;
    }
}
