<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementSeniority;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\SeniorityBonusClause;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The conventional seniority bonus of IDCC 3222 (step 9A.6; conception § 16.3), read from the delivered file. The
 * amounts are the text's: art. 20 and annexe 1 of the agreement of 29 January 2025, repeated by the agreements of
 * 8 April and 17 June 2026 - a monthly amount per level for 151,67 h at 3, 6, 9, 12 and 15 years, nothing before
 * 3 years, none for the cadres. Mode `minimum`: a company bonus (1010) stands in for it up to its amount.
 */
final class AgreementSeniorityTest extends TestCase
{
    public function testClaireBonnetReceivesTheComplementOfTheCompanyBonus(): void
    {
        // Hired 04/01/2010: 16 years on 31/10/2026, last threshold 15 years; TAM-N5E3 at 15 years: 255,87.
        // Her company bonus, 10 % of 2 350,00 = 235,00: the complement is 255,87 − 235,00 = 20,87.
        $bonus = $this->of('TAM-N5E3', '2010-01-04', '2026-10-31', '151.67', '235.00');

        self::assertSame([16, 15], [$bonus->years, $bonus->threshold]);
        self::assertSame(['255.87', '255.87', '20.87'], [(string) $bonus->fullTime->toDecimal(), (string) $bonus->amount->toDecimal(), (string) $bonus->due->toDecimal()]);
        self::assertTrue($bonus->isComplement());
        self::assertFalse($bonus->prorated);
    }

    public function testWithoutACompanyBonusTheWholeAmount(): void
    {
        // N3E2 hired 01/10/2020: 6 years on 31/10/2026 (the anniversary falls in the month), 77,96 at 6 years.
        $bonus = $this->of('N3E2', '2020-10-01', '2026-10-31', '151.67', '0');

        self::assertSame([6, 6, '77.96'], [$bonus->years, $bonus->threshold, (string) $bonus->due->toDecimal()]);
        self::assertFalse($bonus->isComplement());
    }

    public function testACompanyBonusThatCoversItLeavesNothing(): void
    {
        // N3E2 at 15 years: 194,88; a company bonus of 10 % of 2 100,00 = 210,00 covers it.
        $bonus = $this->of('N3E2', '2008-03-01', '2026-10-31', '151.67', '210.00');

        self::assertSame(['194.88', '0.00'], [(string) $bonus->amount->toDecimal(), (string) $bonus->due->toDecimal()]);
        self::assertFalse($bonus->isComplement());
    }

    public function testNothingBeforeThreeYearsThenFromTheMonthOfTheAnniversary(): void
    {
        // Hired 15/11/2023: 2 years and 11 months on 31/10/2026 - nothing.
        $before = $this->of('N1', '2023-11-15', '2026-10-31', '151.67', '0');
        self::assertSame([2, null, '0.00'], [$before->years, $before->threshold, (string) $before->due->toDecimal()]);

        // Hired 15/10/2023: three years on 15/10/2026, read on the month's last day - N1 at 3 years, 36,44, from October.
        self::assertSame('0.00', (string) $this->of('N1', '2023-10-15', '2026-09-30', '151.67', '0')->due->toDecimal(), 'September: 2 years.');
        $october = $this->of('N1', '2023-10-15', '2026-10-31', '151.67', '0');
        self::assertSame([3, 3, '36.44'], [$october->years, $october->threshold, (string) $october->due->toDecimal()]);
    }

    public function testAPartTimeOf24HoursAWeek(): void
    {
        // 104 h a month; N2E2 at 6 years, 75,42 for 151,67 h: 75,42 × 104 ÷ 151,67 = 51,7155…, 51,72.
        $bonus = $this->of('N2E2', '2020-01-06', '2026-01-31', '104', '0');

        self::assertSame(['75.42', '51.72', '51.72'], [(string) $bonus->fullTime->toDecimal(), (string) $bonus->amount->toDecimal(), (string) $bonus->due->toDecimal()]);
        self::assertTrue($bonus->prorated);
        // More hours than the reference: the amount as it is, never raised.
        self::assertSame('75.42', (string) $this->of('N2E2', '2020-01-06', '2026-01-31', '169', '0')->due->toDecimal());
    }

    public function testNoGridForTheCadres(): void
    {
        self::assertNull(AgreementSeniority::of($this->clause('2026-10-31'), 'C-N8E1', new \DateTimeImmutable('2000-01-01'), new \DateTimeImmutable('2026-10-31'), BigDecimal::of('151.67'), Money::zero()));
    }

    private function of(string $level, string $hiredOn, string $payDay, string $hours, string $company): AgreementSeniority
    {
        return AgreementSeniority::of($this->clause($payDay), $level, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($payDay), BigDecimal::of($hours), Money::euros($company))
            ?? throw new \LogicException($level.' has a grid.');
    }

    private function clause(string $day): SeniorityBonusClause
    {
        $definition = AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml'), 'idcc-3222.yaml');
        $now = new \DateTimeImmutable('2026-12-06 10:00');
        $date = new \DateTimeImmutable($day);
        $inForce = [];
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($inForce[$value->key]) || $inForce[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $inForce[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), $now);
            }
        }

        return AgreementTerms::at(CollectiveAgreement::fromDefinition($definition, $now), new RegulatorySnapshot($date, $inForce))->seniorityBonus()
            ?? throw new \LogicException('The seniority grid is in force from 1 March 2025.');
    }
}
