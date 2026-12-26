<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Enum\Payroll\SocialAnomalyCode;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\MonthlyFilingControls;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Tests\Support\SocialFilingFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the simulated social portal finds in the DSN of March 2026, due on 15/04/2026 (lot 13, § 3), one anomaly at a
 * time. R04, by hand: 2 000,00 × 3,50 % = 70,00; 71,00 is one euro away and passes, 71,01 does not.
 */
final class MonthlyFilingControlsTest extends TestCase
{
    use SocialFilingFixtures;

    public function testARightDsnRaisesNothing(): void
    {
        self::assertSame([], $this->said(self::filingContent()));
        self::assertSame([], $this->said(self::filingContent([self::filed(), self::filed('S002', 'Bernard', '290116912304500')])));
    }

    public function testR01NamesEachEmployeeWithoutANir(): void
    {
        $content = self::filingContent([self::filed(nir: null), self::filed('S002', 'Bernard', '')]);

        self::assertSame(['R01 Numéro de sécurité sociale absent : Martin Paul.', 'R01 Numéro de sécurité sociale absent : Bernard Paul.'], $this->said($content), 'Two missing numbers are not a shared one.');
        self::assertSame(['S001'], $this->found($content)[0]->employees);
        self::assertTrue(MonthlyFilingControls::rejects($this->found($content)));
    }

    public function testR02NamesWhoShareANir(): void
    {
        $content = self::filingContent([self::filed(), self::filed('S002', 'Bernard')]);
        self::assertSame(['R02 Le même numéro de sécurité sociale est déclaré pour deux salariés : Martin Paul et Bernard Paul.'], $this->said($content));
        self::assertSame(['S001', 'S002'], $this->found($content)[0]->employees);

        $content = self::filingContent([self::filed(), self::filed('S002', 'Bernard'), self::filed('S003', 'Durand')]);
        self::assertSame(['R02 Le même numéro de sécurité sociale est déclaré pour 3 salariés : Martin Paul, Bernard Paul et Durand Paul.'], $this->said($content));
    }

    public function testR03TheActivityCodeIsMissing(): void
    {
        self::assertSame(['R03 Code APE absent.'], $this->said(self::filingContent(nafCode: null)));
        self::assertSame(['R03 Code APE absent.'], $this->said(self::filingContent(nafCode: '')));
    }

    /** @return iterable<string, array{string, bool, string, bool}> the tax, neutral rate, the net taxable, whether it is found */
    public static function withholdings(): iterable
    {
        yield 'right' => ['70', false, '2000', false];
        yield 'a euro away' => ['71', false, '2000', false];
        yield 'a cent beyond, above' => ['71.01', false, '2000', true];
        yield 'a cent beyond, below' => ['68.99', false, '2000', true];
        yield 'neutral rate, from a grid' => ['400', true, '2000', false];
        yield 'negative net taxable, no tax' => ['0', false, '-150', false];
    }

    #[DataProvider('withholdings')]
    public function testR04ComparesTheTaxWithThePayslipSOwnBaseAndRate(string $tax, bool $neutral, string $netTaxable, bool $found): void
    {
        self::assertSame(
            $found ? ['R04 Le prélèvement à la source de Martin Paul ne correspond pas au net imposable et au taux déclarés.'] : [],
            $this->said(self::filingContent([self::filed(tax: $tax, neutral: $neutral, netTaxable: $netTaxable)])),
            'The sentence gives neither the base nor the amount.',
        );
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function days(): iterable
    {
        yield 'the eve' => ['2026-04-14', [], false];
        yield 'the due date' => ['2026-04-15', [], false];
        yield 'the day after' => ['2026-04-16', ['A01 Dépôt en retard : l’échéance était le 15/04/2026.'], false];
        yield 'three months after' => ['2026-07-15', ['A01 Dépôt en retard : l’échéance était le 15/04/2026.'], false];
        yield 'a day more, and lateness is not said beside it' => ['2026-07-16', ['R05 Le délai de dépôt de ce mois est dépassé de plus de trois mois.'], true];
    }

    /** @param list<string> $expected */
    #[DataProvider('days')]
    public function testTheDueDateThenThreeMonths(string $filedOn, array $expected, bool $rejected): void
    {
        self::assertSame($expected, $this->said(self::filingContent(), $filedOn));
        self::assertSame($rejected, MonthlyFilingControls::rejects($this->found(self::filingContent(), $filedOn)));
    }

    public function testA07TellsAnAddressIncompleteOnceAndAccepts(): void
    {
        $content = self::filingContent([self::filed(street: ' ')]);
        self::assertSame(['A07 Adresse incomplète : Martin Paul.'], $this->said($content));
        self::assertFalse(MonthlyFilingControls::rejects($this->found($content)));
    }

    public function testBlockingAnomaliesComeFirstThenTheDelay(): void
    {
        $content = self::filingContent([self::filed(nir: null, street: null, tax: '10')], null);

        self::assertSame(['R01', 'R03', 'R04', 'A01', 'A07'], array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value, $this->found($content, '2026-05-02')));
    }

    /** The screens lead nowhere from a delay nor from a month the dossier never had, and to a screen from everything else. */
    public function testOnlyTheDelayAndAMissingMonthHaveNothingToCorrect(): void
    {
        foreach (SocialAnomalyCode::cases() as $code) {
            self::assertSame($code->isAboutDelay() || SocialAnomalyCode::PreviousPayMissing === $code, null === $code->correction(), $code->value);
            self::assertDoesNotMatchRegularExpression('/\d,\d{2}|\d{2}\/\d{2}/', $code->explanation(), 'A rule, never an amount nor a date.');
        }
    }

    /** @return list<string> « R01 the sentence » */
    private function said(MonthlyFilingContent $content, string $filedOn = '2026-04-10'): array
    {
        return array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value.' '.$anomaly->motive, $this->found($content, $filedOn));
    }

    /** @return list<SocialAnomaly> */
    private function found(MonthlyFilingContent $content, string $filedOn = '2026-04-10'): array
    {
        return MonthlyFilingControls::of($content, new \DateTimeImmutable($filedOn), new \DateTimeImmutable('2026-04-15'));
    }
}
