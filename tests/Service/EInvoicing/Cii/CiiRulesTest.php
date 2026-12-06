<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Cii;

use App\Service\EInvoicing\Cii\CiiFault;
use App\Service\EInvoicing\Cii\CiiInvoice;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiParty;
use App\Service\EInvoicing\Cii\CiiRules;
use App\Service\EInvoicing\Cii\CiiTotals;
use App\Service\EInvoicing\Cii\CiiVatBreakdown;
use App\Service\Shared\Money;
use App\Tests\Support\SalesInvoiceFixtures as F;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The platform's rules (step 6.3b): FA-2611-0457 and FV-2026-0257 pass them all, and each rule has a
 * case that breaks it - the faults expected computed by hand from the invoice's figures (lines
 * 2 622,00, charges 85,00, base 2 707,00, VAT 541,40, total 3 248,40).
 */
final class CiiRulesTest extends TestCase
{
    /** `fiscal.einvoicing.vat_rates` of 2026. */
    private const array RATES = ['0', '10', '13', '20', '8.5', '19.6', '2.1', '5.5', '7', '20.6', '1.05', '0.9', '1.75', '9.2', '9.6'];

    public function testTheReferenceInvoicesPass(): void
    {
        self::assertSame([], self::check(self::fa0457()));
        self::assertSame([], self::check(\App\Service\EInvoicing\Cii\CiiInvoiceFromSales::map(F::fv0257(), F::company(), F::EU, F::codes())));
    }

    /**
     * @param \Closure(CiiInvoice): CiiInvoice $break
     * @param list<string>                     $codes
     */
    #[DataProvider('broken')]
    public function testEachRuleNamesWhatBreaksIt(\Closure $break, array $codes): void
    {
        self::assertSame($codes, array_map(static fn (CiiFault $fault): string => $fault->code, self::check($break(self::fa0457()))));
    }

    /** @return iterable<string, array{\Closure(CiiInvoice): CiiInvoice, list<string>}> */
    public static function broken(): iterable
    {
        yield 'no number' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['number' => '']), ['BT-1']];
        yield 'no issue date' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['issueDate' => null]), ['BT-2']];
        yield 'no billing frame' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['billingFrame' => '']), ['BT-23']];
        yield 'no seller VAT number' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['seller' => self::party($i->seller, ['vatNumber' => null])]), ['BT-31']];
        yield 'a French buyer without SIREN' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['buyer' => self::party($i->buyer, ['siren' => null])]), ['BT-47']];
        yield 'no VAT breakdown' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['vatBreakdown' => []]), ['BG-23']];
        yield 'lines summed wrong' => [static fn (CiiInvoice $i): CiiInvoice => self::totals($i, ['lineTotal' => '2622.01']), ['BR-CO-10', 'BR-CO-13']];
        yield 'charges forgotten' => [static fn (CiiInvoice $i): CiiInvoice => self::totals($i, ['chargeTotal' => null]), ['BR-CO-12', 'BR-CO-13']];
        yield 'an allowance total with no allowance' => [static fn (CiiInvoice $i): CiiInvoice => self::totals($i, ['allowanceTotal' => '10.00']), ['BR-CO-11', 'BR-CO-13']];
        yield 'the base two cents off' => [static fn (CiiInvoice $i): CiiInvoice => self::totals($i, ['taxBasisTotal' => '2707.02']), ['BR-CO-13', 'G1.53', 'BR-CO-15']];
        yield 'the VAT two cents off' => [static fn (CiiInvoice $i): CiiInvoice => self::totals($i, ['taxTotal' => '541.42']), ['BR-CO-14', 'BR-CO-15']];
        yield 'the amount due wrong' => [static fn (CiiInvoice $i): CiiInvoice => self::totals($i, ['duePayable' => '3248.00']), ['BR-CO-16']];
        yield 'a space in the number' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['number' => 'FA 2611-0457']), ['G1.05']];
        yield 'a number of 36 characters' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['number' => str_repeat('A', 36)]), ['G1.05']];
        yield 'a rate France does not know' => [static fn (CiiInvoice $i): CiiInvoice => self::breakdown($i, ['rate' => BigDecimal::of('33')]), ['G1.24']];
        yield 'a category not admitted' => [static fn (CiiInvoice $i): CiiInvoice => self::breakdown($i, ['category' => 'L']), ['G2.31']];
        yield 'an exemption without reason' => [static fn (CiiInvoice $i): CiiInvoice => self::breakdown($i, ['category' => 'E']), ['G1.41']];
        yield 'a SIREN of eight digits' => [static fn (CiiInvoice $i): CiiInvoice => self::with($i, ['seller' => self::party($i->seller, ['siren' => '51290433'])]), ['G1.63']];
    }

    public function testTheBasesMayDifferByOneCent(): void
    {
        self::assertSame([], self::check(self::breakdown(self::fa0457(), ['base' => Money::euros('2707.01')])));
    }

    public function testASumFaultSaysBothAmounts(): void
    {
        $faults = self::check(self::totals(self::fa0457(), ['duePayable' => '3248.00']));

        self::assertStringContainsString('Le montant à payer vaut 3', $faults[0]->message);
        self::assertStringEndsWith('(BR-CO-16).', $faults[0]->message);
    }

    /** @return list<CiiFault> */
    private static function check(CiiInvoice $invoice): array
    {
        return CiiRules::check($invoice, self::RATES, F::codes()->admittedCategories());
    }

    private static function fa0457(): CiiInvoice
    {
        return CiiInvoiceReader::read((string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/EInvoicing/FA-2611-0457.xml'));
    }

    /** @param array<string, ?string> $amounts */
    private static function totals(CiiInvoice $invoice, array $amounts): CiiInvoice
    {
        return self::with($invoice, ['totals' => self::rebuild($invoice->totals, array_map(static fn (?string $amount): ?Money => null === $amount ? null : Money::euros($amount), $amounts))]);
    }

    /** @param array<string, mixed> $changes the first breakdown line's */
    private static function breakdown(CiiInvoice $invoice, array $changes): CiiInvoice
    {
        $lines = $invoice->vatBreakdown;
        $lines[0] = self::rebuild($lines[0], $changes);

        return self::with($invoice, ['vatBreakdown' => $lines]);
    }

    /** @param array<string, mixed> $changes */
    private static function party(CiiParty $party, array $changes): CiiParty
    {
        return self::rebuild($party, $changes);
    }

    /** @param array<string, mixed> $changes */
    private static function with(CiiInvoice $invoice, array $changes): CiiInvoice
    {
        return self::rebuild($invoice, $changes);
    }

    /**
     * The same readonly object with some constructor arguments changed.
     *
     * @template T of CiiInvoice|CiiParty|CiiTotals|CiiVatBreakdown
     *
     * @param T                    $object
     * @param array<string, mixed> $changes
     *
     * @return T
     */
    private static function rebuild(object $object, array $changes): object
    {
        $class = new \ReflectionClass($object);
        $arguments = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $arguments[$name] = \array_key_exists($name, $changes) ? $changes[$name] : $class->getProperty($name)->getValue($object);
        }

        return $class->newInstanceArgs($arguments);
    }
}
