<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Repository\Accounting\EntryRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Dossier\DossierContext;
use App\Service\Shared\Money;

/**
 * The VAT a month of a construction holds in the template's ledger, drafts included: collected (4457x, credit side) and
 * deductible (4456x, debit side), the month's own liquidation (TVA-AAAA-MM, which empties both) left out - else a month
 * whose return is passed reads 0 and 0 (recette 10.17). The one reading behind the page of the construction and `dossier_get`'s view `month`,
 * so the teacher sees the figure Claude reads.
 */
final readonly class BuildMonthVat
{
    public function __construct(private LedgerReader $ledger, private DossierContext $context, private EntryRepository $entries)
    {
    }

    /** @return array{collected: Money, deductible: Money} */
    public function of(Dossier $template, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->context->within($template, function () use ($template, $from, $to): array {
            $collected = Money::zero();
            $deductible = Money::zero();
            foreach ($this->ledger->trialBalance($template, $from, $to, EntryScope::WithDrafts) as $row) {
                $number = $row->account->getNumber();
                if (str_starts_with($number, '4457')) {
                    $collected = $collected->plus($row->totals->credit)->minus($row->totals->debit);
                } elseif (str_starts_with($number, '4456')) {
                    $deductible = $deductible->plus($row->totals->debit)->minus($row->totals->credit);
                }
            }

            foreach ($this->entries->findByDocumentReference($template, 'TVA-'.$to->format('Y-m')) as $entry) {
                if ($entry->getEntryDate() < $from || $entry->getEntryDate() > $to) {
                    continue;
                }
                foreach ($entry->getLines() as $line) {
                    $number = $line->getAccount()->getNumber();
                    if (str_starts_with($number, '4457')) {
                        $collected = $collected->plus($line->getDebit())->minus($line->getCredit());
                    } elseif (str_starts_with($number, '4456')) {
                        $deductible = $deductible->plus($line->getCredit())->minus($line->getDebit());
                    }
                }
            }

            return ['collected' => $collected, 'deductible' => $deductible];
        });
    }
}
