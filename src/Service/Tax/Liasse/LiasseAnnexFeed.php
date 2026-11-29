<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Service\Assets\Statement\StatementRow;
use App\Service\Closing\Statements\AccountMovement;
use App\Service\Closing\Statements\StatementsReport;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxRounding;

/**
 * The annexed tables fed (step 3.7c), pure: what each case of the 2054 to 2057 and of the 2059-A amounts
 * to in cents, the accounts or assets it reads, then in whole euros - each case rounded once
 * (CorporateTaxRounding), as the 2050 to 2053 are (LiasseFeed). The sources:
 *
 * - the 2054 and 2055 the register of fixed assets (FixedAssetStatements: gross and depreciation at the
 *   start, what entered, what left), each asset by its account;
 * - the 2056, the 2055's dérogatoire and the 2057's renvois the movements of the exercise outside the
 *   à-nouveaux; the 2056's « dont » the income statement;
 * - the 2057 the gross accounts of the balance sheet's receivables and debts posts, by term as the
 *   annexe reads them: at more than one year an account of the layout's `longTerm`, less what the loans'
 *   tables say falls due within the year;
 * - the 2059-A the assets disposed of: cost, depreciation practised, price; the gain or loss is short
 *   term, the company being at the corporate tax and the assets not participations.
 *
 * Nothing is placed by default: an account or asset of no row is reported (`unmapped`).
 */
final readonly class LiasseAnnexFeed
{
    /**
     * @param array<string, int>                    $values   case => whole euros
     * @param array<string, int>                    $cents    case => before rounding
     * @param array<string, list<LiasseFeedSource>> $sources
     * @param list<string>                          $unmapped
     */
    public function __construct(
        public array $values,
        public array $cents,
        public array $sources,
        public array $unmapped,
    ) {
    }

    /**
     * @param list<StatementRow>      $register      the assets of the exercise's register (no totals)
     * @param list<LiasseDisposal>    $disposals     the assets disposed of in the exercise
     * @param list<AccountMovement>   $movements     every account that moved or opened, over the exercise
     * @param array<array-key, Money> $dueWithinYear by loan account: the capital falling due within a year
     */
    public static function compute(LiasseAnnexMapping $mapping, array $register, array $disposals, array $movements, StatementsReport $report, array $dueWithinYear): self
    {
        $cents = [];
        $sources = [];
        $unmapped = [];
        $add = static function (?string $case, Money $amount, LiasseFeedSource $source) use (&$cents, &$sources): void {
            if (null === $case || $amount->isZero()) {
                return;
            }
            $cents[$case] = ($cents[$case] ?? 0) + $amount->cents;
            $sources[$case][] = $source;
        };

        foreach ($register as $row) {
            $found = $mapping->registerRow($row->account);
            $depreciation = [$row->depreciationOpening, $row->dotations, $row->depreciationDecrease];
            $hasDepreciation = [] !== array_filter($depreciation, static fn (Money $amount): bool => !$amount->isZero());
            if (null === $found || ($hasDepreciation && [] === $found['depreciation'])) {
                $unmapped[] = 'Registre '.$row->code.' '.$row->account;
                continue;
            }
            $label = $row->code.' · '.$row->label;
            foreach ([$row->grossOpening, $row->grossIncrease, $row->grossDecrease] as $i => $amount) {
                $add($found['gross'][$i], $amount, new LiasseFeedSource('registre', 'Registre des immobilisations', $row->account, $label, $amount->cents));
            }
            foreach ([] === $found['depreciation'] ? [] : $depreciation as $i => $amount) {
                $add($found['depreciation'][$i], $amount, new LiasseFeedSource('registre', 'Registre des immobilisations, amortissements', $row->account, $label, $amount->cents));
            }
        }

        foreach ($movements as $movement) {
            foreach (LiasseAnnexMapping::MOVEMENT_TABLES as $table) {
                $found = $mapping->movementRow($table, $movement->number);
                if (null === $found) {
                    continue;
                }
                foreach (['opening' => $movement->opening->negated(), 'credit' => $movement->credit, 'debit' => $movement->debit] as $role => $amount) {
                    $add($found[$role], $amount, new LiasseFeedSource($role, 'opening' === $role ? 'À-nouveaux' : ('credit' === $role ? 'Crédits de l’exercice' : 'Débits de l’exercice'), $movement->number, $movement->number, $amount->cents));
                }
            }
        }

        foreach ($report->income as $rubric) {
            foreach ($rubric->posts as $post) {
                foreach ($post->accounts as $account) {
                    $add($mapping->incomeCase($account->number), $account->amount, new LiasseFeedSource($post->post->code, $post->post->label, $account->number, $account->label, $account->amount->cents));
                }
            }
        }

        foreach (LiasseAnnexMapping::SIDES as $side) {
            $node = $mapping->maturities[$side];
            foreach ($node['posts'] as $code) {
                $post = $report->post($code);
                foreach (null === $post ? [] : $post->accounts as $account) {
                    if ($account->depreciation || $account->amount->isZero()) {
                        continue;
                    }
                    $line = $mapping->maturityLine($side, $account->number);
                    if (null === $line) {
                        $unmapped[] = '2057 '.$code.' '.$account->number;
                        continue;
                    }
                    [$within, $beyond] = self::term($account->number, $account->amount, $report->layout->longTerm, $dueWithinYear);
                    $source = static fn (Money $amount): LiasseFeedSource => new LiasseFeedSource($code, $post->post->label, $account->number, $account->label, $amount->cents);
                    $add($line['case'], $account->amount, $source($account->amount));
                    $add($line['short'], $within, $source($within));
                    $add($line['long'], $beyond, $source($beyond));
                    $add($node['short'], $within, $source($within));
                    $add($node['long'], $beyond, $source($beyond));
                }
            }
        }

        $values = [];
        foreach ($cents as $case => $amount) {
            $values[$case] = CorporateTaxRounding::euros($amount);
        }

        foreach ($disposals as $disposal) {
            $code = static fn (string $column): string => LiasseForms::disposalCode($column, $disposal->code);
            $label = $disposal->code.' · '.$disposal->label;
            $origin = CorporateTaxRounding::euros($disposal->cost->cents);
            $other = CorporateTaxRounding::euros($disposal->depreciation->cents);
            $price = CorporateTaxRounding::euros($disposal->price->cents);
            foreach (['origin' => [$disposal->cost, $origin], 'other' => [$disposal->depreciation, $other], 'price' => [$disposal->price, $price]] as $column => [$amount, $euros]) {
                $cents[$code($column)] = $amount->cents;
                $values[$code($column)] = $euros;
                if (!$amount->isZero()) {
                    $sources[$code($column)][] = new LiasseFeedSource('registre', 'Registre des immobilisations, sortie', $disposal->account, $label, $amount->cents);
                }
            }
            $values[$code('tax_free')] = 0;
            // Short term: the whole gain or loss - the price less the residual value -, in the euros declared.
            $values[$code('short')] = $price - ($origin - $other);
        }

        return new self($values, $cents, $sources, $unmapped);
    }

    /**
     * What an account of the 2057 holds at one year at most and beyond (FinancialStatements::maturities's rule).
     *
     * @param list<string>            $longTerm
     * @param array<array-key, Money> $dueWithinYear
     *
     * @return array{0: Money, 1: Money}
     */
    public static function term(string $number, Money $amount, array $longTerm, array $dueWithinYear): array
    {
        if ([] === array_filter($longTerm, static fn (string $prefix): bool => str_starts_with($number, $prefix))) {
            return [$amount, Money::zero()];
        }
        $within = $dueWithinYear[$number] ?? Money::zero();
        $within = $within->compareTo($amount) > 0 ? $amount : $within;
        $within = $within->isNegative() ? Money::zero() : $within;

        return [$within, $amount->minus($within)];
    }
}
