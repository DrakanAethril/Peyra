<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Service\Shared\Money;

/**
 * What Peyra will compute from an accepted chunk, shown before it is sent (conception § 17.4.1), read by the same
 * calculations as the doors: the opening's derived accounts and the amount carried to the balancing account, the
 * totals of each pièce, the provisional cash at the end of each month of the chunk, and the gross and net to pay of each
 * payslip the chunk's payroll computes (the payroll engine's own calculation, BuildPayrollRules), and the amount each
 * settlement pays (what is left due on its invoices, or the partial amount given; step 10.7). The opening's derived
 * accounts include the social debts of the last month of pay before the open exercise (431, 437, 4421). The other amounts
 * an operation's entry takes from what the chunks before left (step 10.7b) are `amounts`, by operation and name, each
 * with the VAT rate it is split by and the account it goes to when it has one: a till's or a bank's takings, an
 * advance and the advances a settlement imputes, a cash discount, a bad debt, the allocation of the result.
 *
 * The cash is provisional: it adds up the treasury lines of the chunk's operations, not what Peyra writes itself on the
 * scenario's days (VAT, salaries and contributions, loan installments, subscriptions, corporate tax, dividends).
 */
final readonly class BuildPreview
{
    /**
     * @param list<array{account: string, label: string, debit: Money, credit: Money, thirdParty?: string, due?: ?\DateTimeImmutable}> $derived the opening's derived accounts, an open invoice's with its third party and due date
     * @param ?array{account: string, debit: Money, credit: Money}                                                           $balancing what Peyra carries to the balancing account
     * @param list<array{path: string, kind: string, thirdParty: string, number: string, excludingTax: Money, vat: Money, includingTax: Money}> $pieces
     * @param list<array{month: string, account: string, balance: Money}>                                                   $cash
     * @param list<array{path: string, month: string, number: string, name: string, gross: Money, netPay: Money}>           $payslips
     * @param list<array{path: string, amount: Money}>                                                                      $settlements
     * @param list<array{path: string, name: string, amount: Money, rate: ?string, account: ?string}>                      $amounts
     */
    public function __construct(
        public array $derived = [],
        public ?array $balancing = null,
        public array $pieces = [],
        public array $cash = [],
        public array $payslips = [],
        public array $settlements = [],
        public array $amounts = [],
    ) {
    }

    /** @param list<array{path: string, month: string, number: string, name: string, gross: Money, netPay: Money}> $payslips */
    public function withPayslips(array $payslips): self
    {
        return new self($this->derived, $this->balancing, $this->pieces, $this->cash, $payslips, $this->settlements, $this->amounts);
    }

    /**
     * The amounts Peyra computed for the operation at that path, in the order it computed them.
     *
     * @return list<array{path: string, name: string, amount: Money, rate: ?string, account: ?string}>
     */
    public function amountsAt(string $path, ?string $name = null): array
    {
        return array_values(array_filter($this->amounts, static fn (array $row): bool => $row['path'] === $path && (null === $name || $row['name'] === $name)));
    }

    /** What the settlement at that path pays, as Peyra computed it; null when the chunk has no settlement there. */
    public function settlementAt(string $path): ?Money
    {
        foreach ($this->settlements as $settlement) {
            if ($settlement['path'] === $path) {
                return $settlement['amount'];
            }
        }

        return null;
    }

    /** The derived account's balance, debit positive, or null when the opening derives nothing there. */
    public function derivedBalance(string $account): ?Money
    {
        $balance = null;
        foreach ($this->derived as $line) {
            if ($line['account'] === $account) {
                $balance = ($balance ?? Money::zero())->plus($line['debit'])->minus($line['credit']);
            }
        }

        return $balance;
    }

    /** The balance of the derived accounts under that root, debit positive (« 3 »: the stocks and their impairment). */
    public function derivedUnder(string $root): Money
    {
        $balance = Money::zero();
        foreach ($this->derived as $line) {
            if (str_starts_with($line['account'], $root)) {
                $balance = $balance->plus($line['debit'])->minus($line['credit']);
            }
        }

        return $balance;
    }

    /**
     * The preview as the connector hands it: amounts as texts, « 1234.50 ».
     *
     * @return array{derived: list<array{account: string, label: string, debit: string, credit: string}>, balancing: ?array{account: string, debit: string, credit: string}, pieces: list<array{path: string, kind: string, third_party: string, number: string, excluding_tax: string, vat: string, including_tax: string}>, cash: list<array{month: string, account: string, balance: string}>, payslips: list<array{path: string, month: string, number: string, name: string, gross: string, net_pay: string}>, settlements: list<array{path: string, amount: string}>, amounts: list<array{path: string, name: string, amount: string, rate: ?string, account: ?string}>}
     */
    public function toArray(): array
    {
        return [
            'derived' => array_map(static fn (array $line): array => ['account' => $line['account'], 'label' => $line['label'], 'debit' => self::text($line['debit']), 'credit' => self::text($line['credit'])], $this->derived),
            'balancing' => null === $this->balancing ? null : ['account' => $this->balancing['account'], 'debit' => self::text($this->balancing['debit']), 'credit' => self::text($this->balancing['credit'])],
            'pieces' => array_map(static fn (array $piece): array => [
                'path' => $piece['path'],
                'kind' => $piece['kind'],
                'third_party' => $piece['thirdParty'],
                'number' => $piece['number'],
                'excluding_tax' => self::text($piece['excludingTax']),
                'vat' => self::text($piece['vat']),
                'including_tax' => self::text($piece['includingTax']),
            ], $this->pieces),
            'cash' => array_map(static fn (array $row): array => ['month' => $row['month'], 'account' => $row['account'], 'balance' => self::text($row['balance'])], $this->cash),
            'payslips' => array_map(static fn (array $slip): array => ['path' => $slip['path'], 'month' => $slip['month'], 'number' => $slip['number'], 'name' => $slip['name'], 'gross' => self::text($slip['gross']), 'net_pay' => self::text($slip['netPay'])], $this->payslips),
            'settlements' => array_map(static fn (array $row): array => ['path' => $row['path'], 'amount' => self::text($row['amount'])], $this->settlements),
            'amounts' => array_map(static fn (array $row): array => ['path' => $row['path'], 'name' => $row['name'], 'amount' => self::text($row['amount']), 'rate' => $row['rate'], 'account' => $row['account']], $this->amounts),
        ];
    }

    private static function text(Money $amount): string
    {
        return (string) $amount->toDecimal();
    }
}
