<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementMinimum;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PHPUnit\Framework\TestCase;

/**
 * The conventional minimum of IDCC 3222 (step 9A.4; conception § 16.3), read from the delivered file. The
 * amounts are the texts': art. 19 and the salary agreements of 29 January 2025 (in force 1 March 2025),
 * 8 April 2026 (1 May 2026) and 17 June 2026 (1 September 2026); the SMIC is 12,02 € an hour (1 823,03 a
 * month) from 1 January 2026 and 12,31 € (1 867,02) from 1 June 2026; the apprentice's shares are F2918's
 * (53 % in the first year from 21 to 25, 61 % in the second), of the higher of the SMIC and the minimum of
 * the job aimed at (D6222-26).
 */
final class AgreementMinimumTest extends TestCase
{
    use StandardPlanFixture;

    public function testN2E2OnTheFirstOfSeptember2026IsAboveTheSmic(): void
    {
        // Accord du 17 juin 2026 : N2E2 1 872,00, au-dessus du SMIC de 1 867,02 (1 872 ÷ 151,67 = 12,34 € > 12,31 €).
        $minimum = $this->minimum('2026-09-30', 'N2E2');
        self::assertSame(187_200, $minimum->amount->cents);
        self::assertFalse($minimum->smicApplies);

        self::assertSame(['tone' => 'passed', 'text' => "Salaire de base au moins égal au minimum conventionnel du niveau N2E2 (1\u{202F}872,00\u{A0}€)"], self::controls('1872.00', $minimum)->items[1]);

        // Kevin Brun at the SMIC (1 867,02 ÷ 151,67 = 12,3098 €, 12,31 € to the cent): the SMIC holds, the agreement does not.
        $controls = self::controls('1867.02', $minimum);
        self::assertSame('passed', $controls->items[0]['tone']);
        self::assertSame(['tone' => 'fault', 'text' => "Salaire de base de 1\u{202F}867,02\u{A0}€ sous le minimum conventionnel du niveau N2E2 (1\u{202F}872,00\u{A0}€) : à revoir dans la fiche du salarié"], $controls->items[1]);
        self::assertSame(1, $controls->faults());
        self::assertSame('Un contrôle du bulletin est en défaut : revoyez-le avant de valider.', $controls->refusal(), 'A fault: it stops the validation at level B like the SMIC.');
    }

    public function testN1InJune2026TheSmicApplies(): void
    {
        // Accord du 8 avril 2026 : N1 1 824,00 ; 1 824 ÷ 151,67 = 12,03 € an hour, under the SMIC of June (12,31 €).
        $minimum = $this->minimum('2026-06-30', 'N1');
        self::assertSame(182_400, $minimum->amount->cents);
        self::assertTrue($minimum->smicApplies);

        $controls = self::controls('1867.02', $minimum);
        self::assertSame(['tone' => 'passed', 'text' => "Minimum conventionnel du niveau N1 (1\u{202F}824,00\u{A0}€) sous le SMIC : le SMIC s’applique"], $controls->items[1]);
        self::assertSame(0, $controls->faults());
    }

    public function testTamN5E3TakesTheGridOfMayInMay(): void
    {
        // Accord du 29 janvier 2025 : TAM-N5E3 2 053,00 until 30 April 2026 ; accord du 8 avril 2026 : 2 071,00 from 1 May.
        $april = $this->minimum('2026-04-30', 'TAM-N5E3');
        $may = $this->minimum('2026-05-31', 'TAM-N5E3');
        self::assertSame(205_300, $april->amount->cents);
        self::assertSame(207_100, $may->amount->cents);

        self::assertSame('passed', self::controls('2060.00', $april)->items[1]['tone'], '2 060,00 ≥ 2 053,00.');
        self::assertSame("Salaire de base de 2\u{202F}060,00\u{A0}€ sous le minimum conventionnel du niveau TAM-N5E3 (2\u{202F}071,00\u{A0}€) : à revoir dans la fiche du salarié", self::controls('2060.00', $may)->items[1]['text']);
    }

    public function testAPartTimeOf24HoursAWeek(): void
    {
        // 24 h a week = 104 h a month; N2E2 on 1 September 2026: 1 872 × 104 ÷ 151,67 = 1 283,6289, 1 283,63.
        $minimum = $this->minimum('2026-09-30', 'N2E2', '104');
        self::assertSame(128_363, $minimum->amount->cents);
        self::assertSame(187_200, $minimum->fullTime->cents);
        self::assertFalse($minimum->smicApplies, 'The hourly rate does not depend on the hours.');
        self::assertTrue($minimum->isMetBy(Money::euros('1283.63')));
        self::assertFalse($minimum->isMetBy(Money::euros('1283.62')));
    }

    public function testALevelOutsideTheGridHasNoMinimum(): void
    {
        $clause = $this->termsOn('2026-09-30')->minimumWage();
        self::assertNotNull($clause);
        self::assertNull(AgreementMinimum::of($clause, 'N9', BigDecimal::of('151.67'), BigDecimal::of('12.31')));
        self::assertNull($this->termsOn('2025-02-28')->minimumWage(), 'No grid before 1 March 2025: no minimum.');
    }

    public function testAnApprenticeOf22AimingAtN3E1(): void
    {
        // Born 10/02/2004, apprentice from 01/09/2025: 22 all through 2026, first year until 31/08/2026.
        $minimum = fn (string $day): int => PayslipControls::apprenticeMinimum(self::regulatoryOn($day), new \DateTimeImmutable('2004-02-10'), new \DateTimeImmutable('2025-09-01'), new \DateTimeImmutable($day), $this->minimum($day, 'N3E1')->fullTime)->cents;

        self::assertSame(96_621, $minimum('2026-04-30'), 'N3E1 1 821,00 under the SMIC of 1 823,03: 53 % × 1 823,03 = 966,2059.');
        self::assertSame(97_626, $minimum('2026-05-31'), 'N3E1 1 842,00 above the SMIC of 1 823,03: 53 % × 1 842,00 = 976,26.');
        self::assertSame(98_952, $minimum('2026-06-30'), 'The SMIC of June (1 867,02) above N3E1: 53 % × 1 867,02 = 989,5206.');
        self::assertSame(115_046, $minimum('2026-09-30'), 'Second year, N3E1 1 886,00: 61 % × 1 886,00 = 1 150,46.');
        self::assertSame(96_621, PayslipControls::apprenticeMinimum(self::regulatoryOn('2026-04-30'), new \DateTimeImmutable('2004-02-10'), new \DateTimeImmutable('2025-09-01'), new \DateTimeImmutable('2026-04-30'))->cents, 'Without an agreement, the SMIC.');
    }

    public function testAnApprenticeUnder21KeepsTheShareOfTheSmic(): void
    {
        // Hugo Marchand, born 12/03/2008, 17 in March 2026: 27 % × 1 823,03 = 492,2181, whatever the job aimed at (N3E1 1 821,00).
        self::assertSame(49_222, PayslipControls::apprenticeMinimum(self::regulatoryOn('2026-03-31'), new \DateTimeImmutable('2008-03-12'), new \DateTimeImmutable('2025-09-01'), new \DateTimeImmutable('2026-03-31'), Money::euros('2500.00'))->cents);
    }

    private static function controls(string $salary, AgreementMinimum $minimum): PayslipControls
    {
        $base = Money::euros($salary);
        // A full-time contract: the hourly rate is the salary ÷ 151,67 h, as the fiche gives it.
        $rate = $base->toDecimal()->dividedBy('151.67', 4, RoundingMode::HalfUp);

        return PayslipControls::of($rate, $base, BigDecimal::of('12.31'), null, $base, BigDecimal::of('4005'), null, 0, $minimum);
    }

    private function minimum(string $day, string $level, string $hours = '151.67'): AgreementMinimum
    {
        $clause = $this->termsOn($day)->minimumWage();
        self::assertNotNull($clause);
        $snapshot = self::regulatoryOn($day);

        return AgreementMinimum::of($clause, $level, BigDecimal::of($hours), $snapshot->decimal('social.smic_hourly')) ?? throw new \LogicException($level.' is in the grid.');
    }

    private function termsOn(string $day): AgreementTerms
    {
        $definition = AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml'), 'idcc-3222.yaml');
        $now = new \DateTimeImmutable('2026-12-06 10:00');
        $date = new \DateTimeImmutable($day);
        // The reading RegulatoryReader makes: for each key, the latest effective date not after the day.
        $inForce = [];
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($inForce[$value->key]) || $inForce[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $inForce[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), $now);
            }
        }

        return AgreementTerms::at(CollectiveAgreement::fromDefinition($definition, $now), new RegulatorySnapshot($date, $inForce));
    }
}
