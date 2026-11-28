<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\Ca3Input;
use App\Service\Tax\Vat\Ca3Value;
use PHPUnit\Framework\TestCase;

final class Ca3InputTest extends TestCase
{
    use VatFixture;

    /** The student types November of the mock-up; the form chains 16 = 10 340, 23 = 6 384, TD = 3 956. */
    public function testATypedFormChainsItsTotals(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $input = Ca3Input::read($form, ['base_A1' => '54 800', 'base_08' => '48 600', 'tax_08' => '9 720', 'base_9B' => '6200', 'tax_9B' => '620', 'tax_19' => '1200', 'tax_20' => '5184', 'tax_16' => '99999', 'base_A2' => '']);

        self::assertSame([], $input['errors']);
        self::assertArrayNotHasKey('16', $input['values'], 'a total is never read from what is typed');
        $values = $form->complete($input['values']);
        $tax = static fn (string $line): ?int => ($values[$line] ?? null)?->tax;
        self::assertSame([10340, 6384, 3956, 0], [$tax('16'), $tax('23'), $tax('28'), $tax('25')]);
    }

    public function testRefusesCents(): void
    {
        $input = Ca3Input::read(Ca3Form::of(self::regulatoryOn('2026-11-30')), ['tax_08' => '9 720,50']);

        self::assertSame(['tax_08' => Ca3Input::FAULT], $input['errors']);
    }

    /** A computed form draws the lines that carry an amount, the totals and the refund; never the energy excise. */
    public function testTheLinesAScreenDraws(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $shown = $form->complete(['08' => new Ca3Value(100, 20)]);
        $lines = static fn (int $group, bool $computed): array => array_map(static fn ($line): string => $line->line, $form->displayed($form->groups[$group]['lines'], $computed, $shown));

        self::assertSame(['08', '16'], $lines(2, true));
        self::assertContains('9B', $lines(2, false));
        self::assertNotContains('X5', $lines(4, false));
        self::assertContains('26', $lines(4, true));
    }
}
