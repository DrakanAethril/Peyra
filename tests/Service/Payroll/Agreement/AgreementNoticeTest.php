<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementNotice;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\NoticeClause;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\TestCase;

/**
 * The notice of IDCC 3222, article 49 of the text of 19 January 2017 (Légifrance, read on 5 December 2026): a month
 * count by category whatever the seniority - ouvriers et employés 2 months dismissed and 1 resigning, TAM 2 and 2,
 * cadres 3 and 3 - with the law's notice (L1234-1: 1 month from six months, 2 from two years) when it is longer in a
 * dismissal; none for a serious or gross misconduct. Seniority counted by hand to the day of the notification.
 */
final class AgreementNoticeTest extends TestCase
{
    use StandardPlanFixture;

    public function testAWorkerOfOneYearDismissedHasTwoMonthsAgainstTheLawsOne(): void
    {
        // Hired 01/06/2025, notified 15/06/2026: 12 months of seniority, the law gives 1 month.
        $proposal = $this->propose('workers', ExitReason::PersonalDismissal, '2025-06-01', '2026-06-15');

        self::assertSame(['2', 'agreement', '1'], [(string) $proposal['months'], $proposal['origin'], (string) $proposal['legalMonths']]);
        self::assertStringContainsString('Préavis proposé : 2 mois (conventionnel, convention IDCC 3222 ; la loi prévoit 1 mois)', (string) $this->sentence('workers', ExitReason::PersonalDismissal, '2025-06-01', '2026-06-15'));
    }

    public function testTheLawsNoticeWinsATie(): void
    {
        // Hired 01/06/2023, notified 15/06/2026: 36 months, the law gives 2 months, the agreement 2: the law's.
        $proposal = $this->propose('workers', ExitReason::EconomicDismissal, '2023-06-01', '2026-06-15');

        self::assertSame(['2', 'legal'], [(string) $proposal['months'], $proposal['origin']]);
        self::assertStringContainsString('(légal, le plus long des deux, convention IDCC 3222 ; la convention prévoit 2 mois)', (string) $this->sentence('workers', ExitReason::EconomicDismissal, '2023-06-01', '2026-06-15'));
    }

    public function testAnExecutiveHasThreeMonthsInEitherDirection(): void
    {
        $dismissed = $this->propose('executives', ExitReason::PersonalDismissal, '2023-06-01', '2026-06-15');
        $resigning = $this->propose('executives', ExitReason::Resignation, '2023-06-01', '2026-06-15');

        self::assertSame(['3', 'agreement', '3', 'agreement'], [(string) $dismissed['months'], $dismissed['origin'], (string) $resigning['months'], $resigning['origin']]);
    }

    public function testATamResigningOwesTwoMonthsAndTheLawAddsNothing(): void
    {
        // Hired 01/06/2025, resignation notified 15/06/2026: the law sets no notice for a resignation.
        $proposal = $this->propose('supervisors', ExitReason::Resignation, '2025-06-01', '2026-06-15');

        self::assertSame(['2', 'agreement', null], [(string) $proposal['months'], $proposal['origin'], $proposal['legalMonths']]);
        self::assertStringContainsString('Préavis proposé : 2 mois (conventionnel, convention IDCC 3222 ; la loi ne fixe rien)', (string) $this->sentence('supervisors', ExitReason::Resignation, '2025-06-01', '2026-06-15'));
    }

    public function testAWorkerRetiringTakesTheLongerOfTheResignationNoticeAndTheLaws(): void
    {
        // 36 months of seniority: the law gives 2 months (L1237-10), the resignation's 1 month is shorter.
        $proposal = $this->propose('workers', ExitReason::Retirement, '2023-06-01', '2026-06-15');

        self::assertSame(['2', 'legal'], [(string) $proposal['months'], $proposal['origin']]);
    }

    public function testNothingForAMisconductOrAnExitWithNoNotice(): void
    {
        self::assertNull($this->propose('workers', ExitReason::PersonalDismissal, '2023-06-01', '2026-06-15', ExitGround::GrossMisconduct));
        self::assertNull($this->propose('workers', ExitReason::PersonalDismissal, '2023-06-01', '2026-06-15', ExitGround::SeriousMisconduct));
        self::assertNull($this->propose('workers', ExitReason::ConventionalTermination, '2023-06-01', '2026-06-15'));
        self::assertNull($this->propose('nobody', ExitReason::PersonalDismissal, '2023-06-01', '2026-06-15'));
        // The sentence of a misconduct is the law's: neither notice nor indemnity.
        self::assertStringContainsString('ni préavis ni indemnité légale', (string) $this->sentence('workers', ExitReason::PersonalDismissal, '2023-06-01', '2026-06-15', ExitGround::GrossMisconduct));
    }

    /**
     * IDCC 787, art. 6.2.4.1: a voluntary departure for retirement is given two months ahead, one under two years of seniority - an
     * executive too, whose resignation takes three (review 9B.R1). Large (T08), hired 11/06/2001: the law says two as well.
     */
    public function testAVoluntaryRetirementReadsTheNoticeItsTextWrites(): void
    {
        $sentence = static fn (string $category, ExitReason $reason, string $hiredOn): string => (string) AgreementNotice::sentence(self::clause('0787'), $category, '0787', $reason, null, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable('2026-06-30'), self::regulatoryOn('2026-06-30'));

        self::assertStringContainsString('2 mois (légal, le plus long des deux, convention IDCC 0787 ; la convention prévoit 2 mois)', $sentence('employees', ExitReason::Retirement, '2001-06-11'));
        self::assertStringContainsString('2 mois (légal', $sentence('executives', ExitReason::Retirement, '2011-03-14'));
        self::assertStringContainsString('1 mois (légal', $sentence('executives', ExitReason::Retirement, '2025-06-01'));
        self::assertStringContainsString('3 mois (conventionnel', $sentence('executives', ExitReason::Resignation, '2011-03-14'));
        // 3222 writes none: the resignation's, three months for its executives.
        self::assertSame('3', (string) ($this->propose('executives', ExitReason::Retirement, '2011-03-14', '2026-06-30')['months'] ?? null));
    }

    /** Step 12.1: the last day before the end of the notice; exactly at its end, a day more, without a notice or a notification, nothing. */
    public function testANoticeCutShortIsSaid(): void
    {
        $shortfall = static fn (string $category, ExitReason $reason, ?string $notified, string $exitOn, ?ExitGround $ground = null): ?string => AgreementNotice::shortfall('' === $category ? null : self::clause(), $category, $reason, $ground, new \DateTimeImmutable('2020-01-06'), null === $notified ? null : new \DateTimeImmutable($notified), new \DateTimeImmutable($exitOn), self::regulatoryOn('2026-06-30'));

        self::assertSame('Un préavis de 3 mois notifié le 02/03/2026 court jusqu’au 01/06/2026 ; le dernier jour du contrat est le 31/05/2026.', $shortfall('executives', ExitReason::Resignation, '2026-03-02', '2026-05-31'));
        self::assertNull($shortfall('executives', ExitReason::Resignation, '2026-03-02', '2026-06-01'));
        self::assertNull($shortfall('executives', ExitReason::Resignation, '2026-03-02', '2026-06-02'));
        // The end of a short month: 31/12 and two months run to 28/02.
        self::assertStringContainsString('court jusqu’au 28/02/2026', (string) $shortfall('workers', ExitReason::PersonalDismissal, '2025-12-31', '2026-02-27'));
        self::assertNull($shortfall('workers', ExitReason::PersonalDismissal, '2025-12-31', '2026-02-28'));
        // Without an agreement, the law's: two months from two years of seniority, nothing for a resignation.
        self::assertStringContainsString('Un préavis de 2 mois', (string) $shortfall('', ExitReason::PersonalDismissal, '2026-03-02', '2026-04-01'));
        self::assertNull($shortfall('', ExitReason::Resignation, '2026-03-02', '2026-03-03'));
        self::assertNull($shortfall('workers', ExitReason::PersonalDismissal, '2026-03-02', '2026-03-02', ExitGround::GrossMisconduct));
        self::assertNull($shortfall('workers', ExitReason::ConventionalTermination, '2026-03-02', '2026-04-01'));
        self::assertNull($shortfall('workers', ExitReason::Resignation, null, '2026-04-01'));
    }

    /** @return ?array{months: \Brick\Math\BigDecimal, origin: 'legal'|'agreement', agreementMonths: \Brick\Math\BigDecimal, legalMonths: ?int} */
    private function propose(string $category, ExitReason $reason, string $hiredOn, string $notifiedOn, ?ExitGround $ground = null): ?array
    {
        $hired = new \DateTimeImmutable($hiredOn);
        $notified = new \DateTimeImmutable($notifiedOn);
        $legal = \App\Service\Payroll\Exit\LegalNotice::months($reason, $ground, $hired, $notified, self::regulatoryOn('2026-06-30'));

        return AgreementNotice::propose(self::clause(), $category, $reason, $ground, AgreementNotice::seniorityMonths($hired, $notified), $legal);
    }

    private function sentence(string $category, ExitReason $reason, string $hiredOn, string $notifiedOn, ?ExitGround $ground = null): ?string
    {
        return AgreementNotice::sentence(self::clause(), $category, '3222', $reason, $ground, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($notifiedOn), self::regulatoryOn('2026-06-30'));
    }

    private static function clause(string $idcc = '3222'): NoticeClause
    {
        $definition = AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-'.$idcc.'.yaml'), 'idcc-'.$idcc.'.yaml');
        $now = new \DateTimeImmutable('2026-12-07 10:00');
        $date = new \DateTimeImmutable('2026-06-30');
        $inForce = [];
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($inForce[$value->key]) || $inForce[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $inForce[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), $now);
            }
        }

        return AgreementTerms::at(CollectiveAgreement::fromDefinition($definition, $now), new RegulatorySnapshot($date, $inForce))->notice()
            ?? throw new \LogicException('The notice clause is in force from 19 January 2017.');
    }
}
