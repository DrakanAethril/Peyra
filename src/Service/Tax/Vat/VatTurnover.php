<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The turnover a return should declare for a period, bridged from accounts 70 (steps 3.1b, 11.2b), pure.
 * Accounts 70 say what was billed; a base is declared when its VAT falls due. Entry by entry, in cents:
 *
 * - a sale whose VAT waits on 445800 (services on receipts), and a credit note on one: nothing yet;
 * - a payment that moves 445800 to 445710, or a rejected one that moves it back: the base collected;
 * - a cut-off entry of the closing (487, 418, 4198) and its reversal: nothing, it bills nobody;
 * - a receipt that left its invoice's VAT on 445800, or moved another amount: the base it should have made due;
 * - any other entry: its accounts 70, and when it has collected VAT its other products (757, 775) and the
 *   advances of 4191 it receives or takes back, less a discount or a bad debt (665, 654).
 *
 * A sale the reading sets apart - goods, or a company on debits, whose VAT waits on 445800; no VAT to a
 * French customer - keeps its accounts 70 here: the preparation does not take it up, and the cadrage says so.
 */
final readonly class VatTurnover
{
    private const array SALES = [VatOperation::DomesticSale, VatOperation::IntraSupply, VatOperation::Export, VatOperation::ForeignServiceSupply];

    /**
     * @param list<array{label: string, amount: int}> $steps     from accounts 70 to the turnover due; empty when they are the same thing
     * @param int                                     $read      what the preparation takes up of it
     * @param list<string>                            $documents the entries it does not take up, or not whole
     * @param string                                  $where     the accounts it is read on this month, as a sentence names them
     */
    private function __construct(public string $label, public int $due, public array $steps, public int $read, public array $documents, public string $where)
    {
    }

    /** @param list<VatEntryFact> $books the period's validated entries, liquidations left out */
    public static function of(array $books, VatReading $reading): self
    {
        $read = [];
        foreach ($reading->items as $item) {
            if (\in_array($item->operation, self::SALES, true)) {
                $read[$item->entryId] = ($read[$item->entryId] ?? 0) + $item->base;
            }
        }
        $apart = array_fill_keys(array_map(static fn (VatApart $entry): int => $entry->entryId, $reading->apart), true);
        $sums = ['revenue' => 0, 'waiting' => 0, 'cutOff' => 0, 'collected' => 0, 'left' => 0, 'advances' => 0, 'others' => 0, 'discounts' => 0];
        $documents = [];
        foreach ($books as $entry) {
            $parts = self::parts($entry, $read[$entry->entryId] ?? 0, isset($apart[$entry->entryId]));
            foreach ($parts as $part => $amount) {
                $sums[$part] += $amount;
            }
            if (array_sum($parts) !== ($read[$entry->entryId] ?? 0)) {
                $documents[] = $entry->document;
            }
        }
        $onReceipts = 0 !== $sums['waiting'] || 0 !== $sums['collected'] || 0 !== $sums['left'];
        $label = 'Chiffre d’affaires (comptes 70'
            .(0 !== $sums['others'] ? ', autres produits taxés' : '')
            .(0 !== $sums['discounts'] ? ', escomptes et créances irrécouvrables 665, 654' : '')
            .($onReceipts ? ', ramenés aux encaissements' : (0 !== $sums['cutOff'] ? ', hors régularisations' : ''))
            .(!$onReceipts && 0 !== $sums['advances'] ? ', acomptes 4191' : '').')';
        $steps = [];
        if ($onReceipts || 0 !== $sums['cutOff'] || 0 !== $sums['advances']) {
            foreach ([
                'revenue' => 'Comptes 70 du mois',
                'waiting' => 'Facturé, TVA en attente d’encaissement (445800)',
                'cutOff' => 'Régularisations sans TVA (487, 418, 4198)',
                'collected' => 'Encaissé, TVA devenue exigible (445710)',
                'left' => 'Encaissé, TVA restée en attente (445800)',
                'advances' => 'Acomptes (4191)',
                'others' => 'Autres produits taxés',
                'discounts' => 'Escomptes et créances irrécouvrables (665, 654)',
            ] as $part => $name) {
                if (0 !== $sums[$part] || 'revenue' === $part) {
                    $steps[] = ['label' => $name, 'amount' => $sums[$part]];
                }
            }
        }

        $where = array_keys(array_filter([
            'les comptes 70' => true,
            'la TVA qui attend au 445800' => 0 !== $sums['waiting'],
            'celle que les encaissements ont virée au 445710' => 0 !== $sums['collected'],
            'les encaissements qui l’y ont laissée' => 0 !== $sums['left'],
            'les acomptes (4191)' => 0 !== $sums['advances'],
            'les régularisations sans TVA (487, 418, 4198)' => 0 !== $sums['cutOff'],
            'les autres produits taxés' => 0 !== $sums['others'],
            'les comptes 665 et 654' => 0 !== $sums['discounts'],
        ]));
        $last = array_pop($where);

        return new self($label, array_sum($sums), $steps, array_sum($read), array_values(array_unique($documents)), [] === $where ? $last : implode(', ', $where).' et '.$last);
    }

    /**
     * What one entry brings to the turnover due, by step of the bridge.
     *
     * @return array<string, int>
     */
    private static function parts(VatEntryFact $entry, int $read, bool $apart): array
    {
        $revenue = $entry->credited('70');
        if (VatEntryReading::isCutOff($entry)) {
            return ['revenue' => $revenue, 'cutOff' => -$revenue];
        }
        if (VatEntryReading::isReceipt($entry)) {
            return ['collected' => $read, 'left' => $entry->leftWaitingBase];
        }
        if (0 !== $entry->leftWaitingTax) {
            return ['left' => $entry->leftWaitingBase];
        }
        $parts = ['revenue' => $revenue];
        $taxed = $entry->touches('4457');
        if ($entry->touches('4458') && 0 !== $revenue && ($taxed ? $entry->touches('4191') : !$apart)) {
            $parts['waiting'] = -$revenue;
        }
        if ($taxed) {
            $parts['others'] = $entry->credited('7') - $revenue;
            $parts['discounts'] = $entry->credited('665') + $entry->credited('654');
            $parts['advances'] = $entry->credited('4191');
        }

        return $parts;
    }
}
