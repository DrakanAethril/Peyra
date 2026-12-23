<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementNotice;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\AgreementTrialPeriod;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The trial period (art. 3.4) and the notice (art. 4.2, 4.6) of IDCC 1486, in the wording in force since 1 May 2023, at the
 * employee's coefficient (step 9C.2).
 */
final class AgreementExit1486Test extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** @return iterable<string, array{string, string, string, int}> level, the longest period, one refused, months of renewal */
    public static function trials(): iterable
    {
        yield 'ETAM 240' => ['E1.1', '2 mois', '3 mois', 2];
        yield 'ETAM 250, last of the first range' => ['E1.2', '2 mois', '9 semaines', 2];
        yield 'ETAM 275, first of the second' => ['E2.1', '3 mois', '4 mois', 3];
        yield 'ETAM 500' => ['E3.3', '3 mois', '4 mois', 3];
        yield 'IC 95' => ['IC1.1', '4 mois', '5 mois', 4];
    }

    #[DataProvider('trials')]
    public function testTheTrialPeriodByCoefficient(string $code, string $allowed, string $refused, int $renewal): void
    {
        $clause = $this->terms()->trialPeriod() ?? throw new \LogicException('In force.');
        $level = self::agreement('1486')->getLevel($code) ?? throw new \LogicException($code);
        $fault = static fn (string $written): ?string => AgreementTrialPeriod::fault($clause, $level->category, 'ETAM', $written, new \DateTimeImmutable('2026-09-07'), $level->coefficient);

        self::assertNull($fault($allowed));
        self::assertStringContainsString('à '.$allowed, (string) $fault($refused));
        self::assertSame($renewal, AgreementTrialPeriod::renewalMonths($clause, $level->category, $level->coefficient));
    }

    public function testTheFicheListsTheRangesOfACategory(): void
    {
        $clause = $this->terms()->trialPeriod() ?? throw new \LogicException('In force.');

        self::assertSame('2 mois jusqu’au coefficient 250, renouvelable une fois (2 mois au plus), puis 3 mois à partir du coefficient 275, renouvelable une fois (3 mois au plus)', AgreementTrialPeriod::proposal($clause, 'etam'));
        self::assertNull(AgreementTrialPeriod::fault($clause, 'etam', 'ETAM', '6 mois', new \DateTimeImmutable('2026-09-07')), 'No coefficient, no range to read.');
    }

    /** @return iterable<string, array{string, ExitReason, string, string, string}> level, reason, hired on, notified on, what the sentence says */
    public static function notices(): iterable
    {
        yield 'IC resigning after 7 years' => ['IC2.3', ExitReason::Resignation, '2019-03-04', '2026-03-02', '3 mois (conventionnel, convention IDCC 1486 ; la loi ne fixe rien)'];
        yield 'IC dismissed after a year' => ['IC1.2', ExitReason::PersonalDismissal, '2025-03-02', '2026-03-02', '3 mois (conventionnel, convention IDCC 1486 ; la loi prévoit 1 mois)'];
        yield 'ETAM 400 dismissed after a year' => ['E3.1', ExitReason::PersonalDismissal, '2025-03-02', '2026-03-02', '2 mois (conventionnel, convention IDCC 1486 ; la loi prévoit 1 mois)'];
        yield 'ETAM 400 resigning after three months' => ['E3.1', ExitReason::Resignation, '2025-12-02', '2026-03-02', '2 mois (conventionnel, convention IDCC 1486 ; la loi ne fixe rien)'];
        yield 'ETAM 355 dismissed after a year' => ['E2.3', ExitReason::PersonalDismissal, '2025-03-02', '2026-03-02', '1 mois (légal, le plus long des deux, convention IDCC 1486 ; la convention prévoit 1 mois)'];
        yield 'ETAM 355 resigning after two years' => ['E2.3', ExitReason::Resignation, '2024-03-02', '2026-03-02', '2 mois (conventionnel'];
        // Art. 4.6: every category, whatever the coefficient.
        yield 'ETAM 400 retiring after a year' => ['E3.1', ExitReason::Retirement, '2025-03-02', '2026-03-02', '1 mois (légal, le plus long des deux, convention IDCC 1486 ; la convention prévoit 1 mois)'];
        yield 'IC retiring after twenty years' => ['IC2.3', ExitReason::Retirement, '2006-03-02', '2026-03-02', '2 mois (légal, le plus long des deux, convention IDCC 1486 ; la convention prévoit 2 mois)'];
    }

    #[DataProvider('notices')]
    public function testTheNotice(string $code, ExitReason $reason, string $hiredOn, string $notifiedOn, string $expected): void
    {
        $level = self::agreement('1486')->getLevel($code) ?? throw new \LogicException($code);

        self::assertStringContainsString('Préavis proposé : '.$expected, (string) AgreementNotice::sentence($this->terms()->notice(), $level->category, '1486', $reason, null, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($notifiedOn), self::regulatoryOn('2026-03-31'), $level->coefficient));
    }

    /** Art. 4.6: four months from 70 on, every category; under 70 the dismissal's. Hired on 01/03/2006, notified on 02/03/2026: the law gives two months. */
    public function testTheNoticeOfAMandatoryRetirementAtSeventy(): void
    {
        $sentence = fn (string $category, int $age): string => (string) AgreementNotice::sentence($this->terms()->notice(), $category, '1486', ExitReason::MandatoryRetirement, null, new \DateTimeImmutable('2006-03-01'), new \DateTimeImmutable('2026-03-02'), self::regulatoryOn('2026-03-31'), 95, $age);

        self::assertStringContainsString('Préavis proposé : 4 mois (conventionnel, convention IDCC 1486 ; la loi prévoit 2 mois)', $sentence('etam', 70));
        self::assertStringContainsString('4 mois (conventionnel', $sentence('executives', 72));
        self::assertStringContainsString('2 mois (légal', $sentence('etam', 69));
        self::assertStringContainsString('3 mois (conventionnel', $sentence('executives', 69));

        // Four months from 02/03/2026 run to 01/07: 30/06, the end of a civil month, is one day short and 31/07 is not.
        $shortfall = fn (string $exitOn): ?string => AgreementNotice::shortfall($this->terms()->notice(), 'executives', ExitReason::MandatoryRetirement, null, new \DateTimeImmutable('2006-03-01'), new \DateTimeImmutable('2026-03-02'), new \DateTimeImmutable($exitOn), self::regulatoryOn('2026-03-31'), 95, 70);
        self::assertSame('Un préavis de 4 mois notifié le 02/03/2026 court jusqu’au 01/07/2026 ; le dernier jour du contrat est le 30/06/2026.', $shortfall('2026-06-30'));
        self::assertNull($shortfall('2026-07-31'));
    }

    private function terms(): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('1486'), self::withAgreement('2026-03-31', '1486'));
    }
}
