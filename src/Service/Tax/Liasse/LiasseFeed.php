<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Service\Closing\Statements\StatementsReport;
use App\Service\Tax\Corporate\CorporateTaxRounding;

/**
 * The tax return fed from the books (step 3.7b, « alimentation automatique depuis la balance »), pure:
 * each account of each post of the financial statements goes to its case (LiasseMapping), each case is
 * rounded once to the euro (CorporateTaxRounding, the one fiscal rounding), then what that rounding
 * leaves is carried by the cases the correspondence names, so that the return holds as the books do:
 *
 * - the 2053's result (HN) is the income statement's result rounded once: the difference goes to a
 *   product when the rounded lines fall short of it, to a charge when they exceed it;
 * - the balance sheet keeps the gap it has in cents, rounded: a balanced balance sheet stays balanced
 *   in euros - the difference goes to a liability when the assets exceed, to an asset otherwise.
 *
 * Every case shows where its amount comes from (the accounts and their posts) and what the rounding
 * added. An account of no case (a fault of the correspondence) is reported, never placed. The annexed
 * tables (step 3.7c) come fed apart (LiasseAnnexFeed) and are taken as they are: no rounding gap is
 * carried onto them, their controls admit it.
 */
final readonly class LiasseFeed
{
    /**
     * @param array<string, int>                     $values   case => whole euros, every case fed or typed of the forms
     * @param array<string, int>                     $cents    case => the books' amount before rounding
     * @param array<string, list<LiasseFeedSource>> $sources  case => the accounts it reads
     * @param array<string, int>                     $rounding case => whole euros the rounding rule added
     * @param list<string>                           $unmapped « post account » of no case
     */
    public function __construct(
        public array $values,
        public array $cents,
        public array $sources,
        public array $rounding,
        public array $unmapped,
    ) {
    }

    public static function compute(LiasseForms $forms, LiasseMapping $mapping, StatementsReport $report, ?LiasseAnnexFeed $annex = null): self
    {
        $cents = $annex->cents ?? [];
        $sources = $annex->sources ?? [];
        $unmapped = $annex->unmapped ?? [];
        foreach ([...$report->assets, ...$report->liabilities, ...$report->income] as $rubric) {
            foreach ($rubric->posts as $post) {
                foreach ($post->accounts as $account) {
                    if ($account->amount->isZero()) {
                        continue;
                    }
                    $case = $mapping->caseFor($post->post->code, $account->depreciation, $account->number);
                    if (null === $case) {
                        $unmapped[] = $post->post->code.' '.$account->number;
                        continue;
                    }
                    $cents[$case] = ($cents[$case] ?? 0) + $account->amount->cents;
                    $sources[$case][] = new LiasseFeedSource($post->post->code, $post->post->label, $account->number, $account->label, $account->amount->cents);
                }
            }
        }

        $values = [];
        foreach ($forms->enteredCodes() as $code) {
            $values[$code] = $annex->values[$code] ?? CorporateTaxRounding::euros($cents[$code] ?? 0);
        }
        foreach (array_keys($cents) as $code) {
            if (!\array_key_exists($code, $values)) {
                throw new \LogicException(\sprintf('The correspondence %s feeds %s, a case no form carries.', $mapping->chart, $code));
            }
        }

        $rounding = [];
        $completed = LiasseCalculator::complete($forms, $values);
        $short = CorporateTaxRounding::euros($report->netResult()->amount->cents) - $completed[$forms->role('net_result')];
        if (0 !== $short) {
            $case = $mapping->roundingCase($short > 0 ? 'products' : 'charges');
            $values[$case] += abs($short);
            $rounding[$case] = abs($short);
        }

        $completed = LiasseCalculator::complete($forms, $values);
        $gap = $completed[$forms->role('assets_gross')] - $completed[$forms->role('assets_depreciation')] - $completed[$forms->role('liabilities')];
        $excess = $gap - CorporateTaxRounding::euros($report->gap()->cents);
        if (0 !== $excess) {
            $case = $mapping->roundingCase($excess > 0 ? 'liabilities' : 'assets');
            $values[$case] += abs($excess);
            $rounding[$case] = ($rounding[$case] ?? 0) + abs($excess);
        }

        return new self($values, $cents, $sources, $rounding, $unmapped);
    }
}
