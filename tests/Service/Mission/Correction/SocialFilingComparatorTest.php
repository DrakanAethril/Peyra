<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Service\Mission\Correction\SocialFilingComparator;
use App\Service\Mission\Correction\SocialFilingComparison;
use App\Service\Mission\Correction\SocialFilingGap;
use App\Service\Payroll\Filing\SocialFilingFacts;
use PHPUnit\Framework\TestCase;

/**
 * § 5.4 of lot 13, on facts written by hand: the DSN of August 2026 due on 15/09, the leave of T07 Patrick Desgranges
 * from 07/04 to 24/04/2026 due on 14/04, the end of S011 Yanis Chabert's contract on 30/09 due on 07/10.
 *
 * @phpstan-import-type SocialFact from SocialFilingFacts
 */
final class SocialFilingComparatorTest extends TestCase
{
    public function testTheSameFilingsHaveNoGapWhateverTheirNumbers(): void
    {
        $comparison = SocialFilingComparator::compare(
            [self::monthly(), self::leave(), self::end()],
            [self::end(['number' => 'DSN-2026-000007']), self::monthly(['number' => 'DSN-2026-000008', 'filedOn' => '2026-09-15']), self::leave(['number' => 'DSN-2026-000009'])],
        );

        self::assertSame([], $comparison->gaps);
        self::assertSame([3, 3, 1, 2], [$comparison->expectedCount(), $comparison->conformingCount(), $comparison->conformingMonthly(), $comparison->conformingEvents()]);
        self::assertSame([[], []], [$comparison->extra, $comparison->rejected]);
    }

    public function testWhatWasNotFiledIsAGapEach(): void
    {
        $comparison = SocialFilingComparator::compare([self::monthly(), self::leave()], []);

        self::assertSame([
            'DSN d’août 2026 : non déposée (échéance le 15/09/2026).',
            'Signalement d’arrêt de travail · T07 Patrick Desgranges : non fait (échéance le 14/04/2026).',
        ], self::sentences($comparison));
        self::assertSame(0, $comparison->conformingCount());
    }

    public function testADelayMissedIsAGapUnlessTheAnswerKeyMissedItToo(): void
    {
        $late = ['filedOn' => '2026-09-20'];
        $comparison = SocialFilingComparator::compare([self::monthly()], [self::monthly($late)]);
        self::assertSame(['DSN d’août 2026 : déposée le 20/09/2026, hors délai (échéance le 15/09/2026).'], self::sentences($comparison));
        self::assertSame(0, $comparison->conformingMonthly());

        self::assertSame([], SocialFilingComparator::compare([self::monthly($late)], [self::monthly($late)])->gaps);

        $event = SocialFilingComparator::compare([self::leave()], [self::leave(['filedOn' => '2026-04-16'])]);
        self::assertSame(['Signalement d’arrêt de travail · T07 Patrick Desgranges : fait le 16/04/2026, hors délai (échéance le 14/04/2026).'], self::sentences($event));
    }

    /** Reported in time, corrected after the due date: it was in time, and the correction is what is read. */
    public function testAReplacementCountsOnceAndKeepsTheDayOfTheFirst(): void
    {
        $comparison = SocialFilingComparator::compare([self::leave()], [self::leave(['number' => 'DSN-2026-000005', 'filedOn' => '2026-04-20', 'replaces' => ['DSN-2026-000004' => '2026-04-10']])]);

        self::assertSame([], $comparison->gaps);
        self::assertSame([], $comparison->extra);
    }

    public function testEachDayTypedWrongIsAGapOnOneFiling(): void
    {
        $dates = ['firstDay' => '2026-04-07', 'lastWorkedOn' => '2026-04-05', 'expectedEnd' => '2026-04-25', 'noticedOn' => '2026-04-08'];
        $comparison = SocialFilingComparator::compare([self::leave()], [self::leave(['dates' => $dates])]);

        self::assertSame([
            'Signalement d’arrêt de travail · T07 Patrick Desgranges : dernier jour travaillé le 05/04/2026 au lieu du 06/04/2026.',
            'Signalement d’arrêt de travail · T07 Patrick Desgranges : fin prévue le 25/04/2026 au lieu du 24/04/2026.',
            'Signalement d’arrêt de travail · T07 Patrick Desgranges : avis reçu le 08/04/2026 au lieu du 07/04/2026.',
        ], self::sentences($comparison));
        self::assertSame([1, 0], [$comparison->expectedEvents, $comparison->conformingEvents()]);

        $return = self::leave(['nature' => 'return', 'dates' => ['returnOn' => '2026-04-20']]);
        self::assertSame(['Signalement de reprise anticipée · T07 Patrick Desgranges : reprise le 21/04/2026 au lieu du 20/04/2026.'], self::sentences(SocialFilingComparator::compare([$return], [['dates' => ['returnOn' => '2026-04-21']] + $return])));

        $interviewed = self::end(['dates' => ['lastWorkedOn' => '2026-09-30', 'interviewOn' => '2026-09-01']]);
        self::assertSame(['Signalement de fin de contrat · S011 Yanis Chabert : entretien préalable, aucune date saisie, 01/09/2026 attendu.'], self::sentences(SocialFilingComparator::compare([$interviewed], [self::end()])));
        self::assertSame(['Signalement de fin de contrat · S011 Yanis Chabert : entretien préalable le 01/09/2026, aucune date attendue.'], self::sentences(SocialFilingComparator::compare([self::end()], [$interviewed])));
    }

    public function testAnEmployeeIsFoundByNumberElseByName(): void
    {
        self::assertSame([], SocialFilingComparator::compare([self::leave()], [self::leave(['employee' => 'T21', 'name' => ' patrick  DESGRANGES'])])->gaps, 'un autre matricule');
        self::assertSame([], SocialFilingComparator::compare([self::leave()], [self::leave(['name' => 'Patrick Desgrange'])])->gaps, 'un nom corrigé depuis');

        // His own matricule taken by somebody else: the name decides.
        $comparison = SocialFilingComparator::compare([self::leave()], [
            self::leave(['number' => 'DSN-2026-000002', 'name' => 'Luc Ferrand', 'dates' => ['firstDay' => '2026-03-02'] + self::leave()['dates']]),
            self::leave(['number' => 'DSN-2026-000003', 'employee' => 'T21']),
        ]);
        self::assertSame([], $comparison->gaps);
        self::assertSame([['number' => 'DSN-2026-000002', 'subject' => 'Signalement d’arrêt de travail · T07 Luc Ferrand']], $comparison->extra);

        $wrong = SocialFilingComparator::compare([self::leave()], [self::leave(['employee' => 'T08', 'name' => 'Aline Roche'])]);
        self::assertCount(1, $wrong->gaps, 'Signalé pour quelqu’un d’autre : non fait, et un dépôt en plus.');
        self::assertCount(1, $wrong->extra);
    }

    /** Two leaves of the same employee, reported in another order. */
    public function testEachEventIsComparedWithTheOneOfTheSameDays(): void
    {
        $second = self::leave(['number' => 'DSN-2026-000006', 'dates' => ['firstDay' => '2026-05-11', 'lastWorkedOn' => '2026-05-10', 'expectedEnd' => '2026-05-15', 'noticedOn' => '2026-05-11'], 'filedOn' => '2026-05-12', 'dueOn' => '2026-05-19']);

        self::assertSame([], SocialFilingComparator::compare([self::leave(), $second], [$second, self::leave()])->gaps);
        self::assertCount(1, SocialFilingComparator::compare([self::leave(), $second], [$second])->gaps);
    }

    public function testRejectionsAndFilingsBeyondTheAnswerKeyTakeNothingAway(): void
    {
        $comparison = SocialFilingComparator::compare([self::monthly()], [
            self::monthly(['number' => 'DSN-2026-000001', 'accepted' => false]),
            self::monthly(['number' => 'DSN-2026-000002', 'month' => '2026-07', 'filedOn' => '2026-08-20', 'dueOn' => '2026-08-15']),
            self::monthly(['number' => 'DSN-2026-000003']),
        ]);

        self::assertSame([], $comparison->gaps);
        self::assertSame([1, 1], [$comparison->expectedCount(), $comparison->conformingCount()]);
        self::assertSame([['number' => 'DSN-2026-000002', 'subject' => 'DSN de juillet 2026']], $comparison->extra);
        self::assertSame([['number' => 'DSN-2026-000001', 'subject' => 'DSN d’août 2026']], $comparison->rejected);

        self::assertCount(1, SocialFilingComparator::compare([self::monthly()], [self::monthly(['accepted' => false])])->gaps, 'Un rejet n’est pas un dépôt.');
    }

    public function testTheStartingPointIsLeftOutOnBothSides(): void
    {
        $july = self::monthly(['number' => 'DSN-2026-000001', 'month' => '2026-07', 'filedOn' => '2026-08-20', 'dueOn' => '2026-08-15']);
        $first = self::monthly(['number' => 'DSN-2026-000002', 'filedOn' => '2026-09-05']);
        $refused = self::monthly(['number' => 'DSN-2026-000003', 'accepted' => false]);
        $baseline = [$july, $first, $refused];
        self::assertSame([], SocialFilingFacts::outside($baseline, $baseline));

        $again = self::monthly(['number' => 'DSN-2026-000005', 'filedOn' => '2026-09-12', 'replaces' => ['DSN-2026-000002' => '2026-09-05', 'DSN-2026-000004' => '2026-09-10']]);
        $expected = SocialFilingFacts::outside([$july, $refused, $again], $baseline);
        self::assertSame([['start' => 'DSN-2026-000002', 'replaces' => ['DSN-2026-000004' => '2026-09-10']] + $again], array_map(static fn (array $fact): array => ['start' => $fact['start'], 'replaces' => $fact['replaces']] + $fact, $expected));

        self::assertSame([], SocialFilingComparator::compare($expected, $expected)->gaps);
        $kept = SocialFilingComparator::compare($expected, SocialFilingFacts::outside($baseline, $baseline));
        self::assertSame(['DSN d’août 2026 : le dépôt DSN-2026-000002 du dossier de départ n’a pas été remplacé.'], self::sentences($kept));
        self::assertSame([], $kept->extra);

        // Filed on a dossier that held nothing, the same number is another filing.
        self::assertCount(1, SocialFilingFacts::outside([self::monthly(['number' => 'DSN-2026-000001'])], $baseline));
    }

    public function testTheSameErrorOfTwoStudentsHasOneSignature(): void
    {
        $one = SocialFilingComparator::compare([self::monthly()], [])->gaps[0];
        $other = SocialFilingComparator::compare([self::monthly()], [self::monthly(['accepted' => false])])->gaps[0];
        self::assertSame($one->signature(), $other->signature());
    }

    /** @return list<string> */
    private static function sentences(SocialFilingComparison $comparison): array
    {
        return array_map(static fn (SocialFilingGap $gap): string => $gap->sentence(), $comparison->gaps);
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return SocialFact
     */
    private static function monthly(array $changes = []): array
    {
        /** @var SocialFact $fact */
        $fact = $changes + ['number' => 'DSN-2026-000001', 'nature' => 'monthly', 'month' => '2026-08', 'employee' => null, 'name' => null, 'accepted' => true, 'filedOn' => '2026-09-10', 'dueOn' => '2026-09-15', 'replaces' => [], 'start' => null, 'dates' => []];

        return $fact;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return SocialFact
     */
    private static function leave(array $changes = []): array
    {
        /** @var SocialFact $fact */
        $fact = $changes + ['number' => 'DSN-2026-000001', 'nature' => 'sick_leave', 'month' => '2026-04', 'employee' => 'T07', 'name' => 'Patrick Desgranges', 'accepted' => true, 'filedOn' => '2026-04-10', 'dueOn' => '2026-04-14', 'replaces' => [], 'start' => null, 'dates' => ['firstDay' => '2026-04-07', 'lastWorkedOn' => '2026-04-06', 'expectedEnd' => '2026-04-24', 'noticedOn' => '2026-04-07']];

        return $fact;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return SocialFact
     */
    private static function end(array $changes = []): array
    {
        /** @var SocialFact $fact */
        $fact = $changes + ['number' => 'DSN-2026-000002', 'nature' => 'contract_end', 'month' => '2026-09', 'employee' => 'S011', 'name' => 'Yanis Chabert', 'accepted' => true, 'filedOn' => '2026-10-02', 'dueOn' => '2026-10-07', 'replaces' => [], 'start' => null, 'dates' => ['lastWorkedOn' => '2026-09-30', 'interviewOn' => null]];

        return $fact;
    }
}
