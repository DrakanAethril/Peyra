<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The preparatory state of the « déclaration européenne de services » (step 9C.4, pure): by month, what
 * each business customer of another member state was invoiced without VAT, credit notes taken off. The
 * month is the invoice's, for want of better: the tax becomes chargeable in the customer's state when the service is done
 * or a deposit received (BOI-TVA-DECLA-20-20-40, § 160 and 230, read on 2026-12-23), whatever the supplier's own regime,
 * and no entry carries that day - the screen says so. Nothing is filed, no file is made.
 */
final class ServicesDeclaration
{
    /**
     * @param list<VatItem>                                                $items     the foreign service supplies read, of customers of another member state only
     * @param array<int, array{id: int, name: string, vatNumber: ?string}> $customers entry id => its customer
     *
     * @return list<ServicesDeclarationMonth> oldest first
     */
    public static function of(array $items, array $customers): array
    {
        /** @var array<string, array<int, array{name: string, vatNumber: ?string, amount: int, documents: list<array{entryId: int, document: string}>}>> $months */
        $months = [];
        foreach ($items as $item) {
            $customer = $customers[$item->entryId] ?? null;
            if (null === $customer) {
                continue;
            }
            $month = $item->date->format('Y-m-01');
            $months[$month][$customer['id']] ??= ['name' => $customer['name'], 'vatNumber' => $customer['vatNumber'], 'amount' => 0, 'documents' => []];
            $months[$month][$customer['id']]['amount'] += $item->base;
            $months[$month][$customer['id']]['documents'][] = ['entryId' => $item->entryId, 'document' => $item->document];
        }
        ksort($months);
        $declarations = [];
        foreach ($months as $month => $rows) {
            usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            $declarations[] = new ServicesDeclarationMonth(new \DateTimeImmutable($month), $rows, array_sum(array_column($rows, 'amount')));
        }

        return $declarations;
    }
}
