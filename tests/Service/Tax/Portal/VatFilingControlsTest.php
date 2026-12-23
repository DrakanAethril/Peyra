<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Portal;

use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Portal\VatFilingControls;
use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\Ca3Value;
use App\Service\Tax\Vat\VatPeriod;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/**
 * What the simulated tax portal refuses of a CA3 (step 3.2), on November 2026 of the mock-up 3 written by
 * hand: 08 48 600 / 9 720, 9B 6 200 / 620 (16 = 10 340), 19 = 1 200, 20 = 5 184 (23 = 6 384), TD = 28 = 3 956.
 */
final class VatFilingControlsTest extends TestCase
{
    use VatFixture;

    public function testTheMockUpsNovemberIsAcceptedInDecember(): void
    {
        self::assertSame([], VatFilingControls::check(self::form(), self::november(), self::period(), new \DateTimeImmutable('2026-12-10'), 0));
        self::assertSame([], VatFilingControls::check(self::form(), self::november(), self::period(), new \DateTimeImmutable('2027-01-05'), null), 'Late is accepted: the portal does not refuse it.');
    }

    public function testAPeriodNotOverIsRefused(): void
    {
        $faults = VatFilingControls::check(self::form(), self::november(), self::period(), new \DateTimeImmutable('2026-11-30'), null);

        self::assertSame(['CA3-E01'], self::codes($faults));
        self::assertSame('Période non échue : la déclaration de novembre 2026 se dépose à partir du 01/12/2026.', $faults[0]->motive);
    }

    public function testATotalThatIsNotItsLinesIsRefused(): void
    {
        $declared = self::november();
        $declared[self::form()->role('gross_vat')] = new Ca3Value(null, 10_000);
        $faults = VatFilingControls::check(self::form(), $declared, self::period(), new \DateTimeImmutable('2026-12-10'), null);

        self::assertSame(['CA3-E02'], self::codes($faults));
        self::assertSame("Ligne 16 différente du calcul de ses lignes : 10\u{202F}000 € déclarés, 10\u{202F}340 € attendus.", $faults[0]->motive);
    }

    public function testARefundOverTheCreditIsRefused(): void
    {
        $declared = self::november();
        $declared[self::form()->role('refund')] = new Ca3Value(null, 500);
        $faults = VatFilingControls::check(self::form(), $declared, self::period(), new \DateTimeImmutable('2026-12-10'), null);

        self::assertContains('CA3-E03', self::codes($faults));
    }

    /** October's return carried 800 of credit: November must take it up on line 22 (23 = 7 184, TD = 28 = 3 156). */
    public function testTheCreditCarriedMustBeThePreviousReturns(): void
    {
        $faults = VatFilingControls::check(self::form(), self::november(), self::period(), new \DateTimeImmutable('2026-12-10'), 800);
        self::assertSame(['CA3-E04'], self::codes($faults));
        self::assertSame('Ligne 22 : crédit reporté de 0 €, la déclaration précédente déposée en reporte 800 €.', $faults[0]->motive);
        // Where the tool's calculation is hidden: the same motive, without the credit expected (step 11.2b).
        $faults = VatFilingControls::check(self::form(), self::november(), self::period(), new \DateTimeImmutable('2026-12-10'), 800, false);
        self::assertSame('Ligne 22 : le crédit reporté de 0 € n’est pas celui de la déclaration précédente déposée, ligne 27.', $faults[0]->motive);

        $carried = self::november([['22', new Ca3Value(null, 800)]]);
        self::assertSame(7184, $carried[self::form()->role('deductible_vat')]->tax);
        self::assertSame(3156, $carried[self::form()->role('net_vat_due')]->tax);
        self::assertSame([], VatFilingControls::check(self::form(), $carried, self::period(), new \DateTimeImmutable('2026-12-10'), 800));
    }

    /**
     * The detail typed line by line (the totals are the form's), plus lines of a case.
     *
     * @param list<array{string, Ca3Value}> $more
     *
     * @return array<string, Ca3Value>
     */
    private static function november(array $more = []): array
    {
        $detail = [];
        foreach ([['A1', new Ca3Value(54_800)], ['08', new Ca3Value(48_600, 9_720)], ['9B', new Ca3Value(6_200, 620)], ['19', new Ca3Value(null, 1_200)], ['20', new Ca3Value(null, 5_184)], ...$more] as [$line, $value]) {
            $detail[$line] = $value;
        }

        return self::form()->complete($detail);
    }

    private static function form(): Ca3Form
    {
        return Ca3Form::of(self::regulatoryOn('2026-11-30'));
    }

    private static function period(): VatPeriod
    {
        return new VatPeriod(new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-30'));
    }

    /**
     * @param list<PortalFault> $faults
     *
     * @return list<string>
     */
    private static function codes(array $faults): array
    {
        return array_map(static fn (PortalFault $fault): string => $fault->code, $faults);
    }
}
