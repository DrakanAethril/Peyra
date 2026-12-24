<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Enum\Payroll\SocialFilingNature;
use App\Service\Mission\Play\SocialFilingDetections;
use App\Service\Payroll\Filing\SocialFilingHead;
use App\Service\Payroll\Filing\SocialFilingHeads;
use PHPUnit\Framework\TestCase;

/** What a dossier's filings are worth together (lot 13, step 13.5), and what ticks the two tasks a mission detects. */
final class SocialFilingHeadsTest extends TestCase
{
    public function testAReplacedFilingIsNotInForceAndTheLatestMonthIsRead(): void
    {
        $filings = new SocialFilingHeads([
            self::monthly('1', '2026-02'),
            self::monthly('2', '2026-03'),
            self::monthly('3', '2026-02', replaces: '1'),
            self::leave('4', 'S001'),
            self::monthly('5', '2026-04', accepted: false),
            self::monthly('6', '2026-02', replaces: '3'),
        ]);

        self::assertSame(['2', '4', '6'], self::numbers($filings->inForce()));
        self::assertSame('2', $filings->lastMonthly()?->number, 'Avril a été rejeté.');
        self::assertSame(['4'], self::numbers($filings->eventsInForce()));
        self::assertSame(['1', '3'], self::numbers($filings->replacedBy($filings->filings[5])));
        self::assertSame(['5'], self::numbers($filings->leftRejected()));
        self::assertNull(new SocialFilingHeads([])->lastMonthly());
    }

    /** A rejected replacement takes the place of nothing. */
    public function testARejectedReplacementLeavesTheFirstInForce(): void
    {
        $filings = new SocialFilingHeads([self::monthly('1', '2026-02'), self::monthly('2', '2026-02', accepted: false, replaces: '1')]);

        self::assertSame(['1'], self::numbers($filings->inForce()));
        self::assertSame(['2'], self::numbers($filings->leftRejected()), 'Rejeté après un dépôt accepté : resté sans suite.');
    }

    public function testATaskIsTickedByAStudentsFilingAcceptedWithNoRejectionLeft(): void
    {
        $done = static fn (array $filings): array => [SocialFilingDetections::isDone(new SocialFilingHeads(array_values($filings)), false), SocialFilingDetections::isDone(new SocialFilingHeads(array_values($filings)), true)];

        self::assertSame([false, false], $done([]));
        self::assertSame([true, false], $done([self::monthly('1', '2026-03')]));
        self::assertSame([false, true], $done([self::leave('1', 'S001')]));
        self::assertSame([false, false], $done([self::monthly('1', '2026-03', accepted: false)]));
        self::assertSame([true, false], $done([self::monthly('1', '2026-03', accepted: false), self::monthly('2', '2026-03')]), 'Déposée de nouveau après le rejet.');
        self::assertSame([false, false], $done([self::monthly('1', '2026-02'), self::monthly('2', '2026-03', accepted: false)]), 'Mars est resté rejeté.');
        self::assertSame([true, false], $done([self::monthly('1', '2026-03'), self::leave('2', 'S001', accepted: false)]), 'L’un ne retient pas l’autre.');
        self::assertSame([false, false], $done([self::leave('1', 'S001'), self::leave('2', 'S002', accepted: false)]));
        self::assertSame([false, true], $done([self::leave('1', 'S002', accepted: false), self::leave('2', 'S001')]), 'Rejeté pour le mauvais salarié, puis accepté pour le bon : rien d’autre à signaler.');
        // What the starting point holds, filed by a teacher or by the installation, is not the mission's work.
        self::assertSame([false, false], $done([self::monthly('1', '2026-02', byStudent: false), self::leave('2', 'S001', byStudent: false)]));
        self::assertSame([true, false], $done([self::monthly('1', '2026-02', byStudent: false), self::monthly('2', '2026-03')]));
    }

    private static function monthly(string $number, string $month, bool $accepted = true, ?string $replaces = null, bool $byStudent = true): SocialFilingHead
    {
        $start = new \DateTimeImmutable($month.'-01');

        return new SocialFilingHead(1, $number, SocialFilingNature::Monthly, $start, null, $accepted, $replaces, $start->modify('+34 days'), $start->modify('+45 days'), $byStudent);
    }

    private static function leave(string $number, string $employee, bool $accepted = true, bool $byStudent = true): SocialFilingHead
    {
        $start = new \DateTimeImmutable('2026-03-01');

        return new SocialFilingHead(1, $number, SocialFilingNature::SickLeave, $start, $employee, $accepted, null, $start, $start->modify('+7 days'), $byStudent);
    }

    /**
     * @param list<SocialFilingHead> $filings
     *
     * @return list<string>
     */
    private static function numbers(array $filings): array
    {
        return array_column($filings, 'number');
    }
}
