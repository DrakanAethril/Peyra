<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

/**
 * Which programmed customers' answers fall due at the dossier's date (lot 6, step 6.3e, pure):
 *
 * - a response naming a customer answers that customer's invoices; a response for all answers the
 *   invoices of the customers no response names - a customer's own responses replace the general ones;
 * - it answers the first `count` invoices it targets, in the order they were deposited (null: all);
 * - it falls due `delayDays` after the dossier's day of the deposit, and is written once that day is
 *   reached - never twice: what was written or set aside is passed in `$done`.
 *
 * The invoices are those that reached their buyer (deposited, not rejected) since the mission was given;
 * the caller reads them. The answers come out in the order the platform writes them: by day due, then
 * by invoice in the order of deposit, then in the mission's order.
 */
final class CustomerResponseSchedule
{
    /**
     * @param list<CustomerResponse>                                                       $responses in the mission's order
     * @param list<array{id: int, customer: string, depositedOn: \DateTimeImmutable}> $invoices  in the order they were deposited
     * @param array<int, list<string>>                                                    $done      invoice id => the keys already written or set aside
     *
     * @return list<DueResponse>
     */
    public static function due(array $responses, array $invoices, array $done, \DateTimeImmutable $on): array
    {
        $named = [];
        foreach ($responses as $response) {
            if (null !== $response->customer) {
                $named[$response->customer] = true;
            }
        }
        $day = $on->format('Y-m-d');
        $due = [];
        foreach ($responses as $order => $response) {
            $targets = array_values(array_filter($invoices, static fn (array $invoice): bool => null === $response->customer ? !isset($named[$invoice['customer']]) : $invoice['customer'] === $response->customer));
            if (null !== $response->count) {
                $targets = \array_slice($targets, 0, $response->count);
            }
            foreach ($targets as $invoice) {
                if (\in_array($response->key, $done[$invoice['id']] ?? [], true)) {
                    continue;
                }
                $dueOn = $invoice['depositedOn']->setTime(0, 0)->modify(\sprintf('+%d days', $response->delayDays));
                if ($dueOn->format('Y-m-d') > $day) {
                    continue;
                }
                $position = array_search($invoice, $invoices, true);
                $due[] = ['row' => new DueResponse($invoice['id'], $response, $dueOn), 'sort' => [$dueOn->format('Y-m-d'), $position, $order]];
            }
        }
        usort($due, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return array_map(static fn (array $entry): DueResponse => $entry['row'], $due);
    }
}
