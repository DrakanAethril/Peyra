<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\MonthlyFilingState;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Enum\Payroll\SocialFilingType;
use App\Service\Payroll\Filing\MonthlyFilingChanges;
use App\Service\Payroll\Filing\MonthlyFilingContent;
use App\Service\Payroll\Filing\MonthlyFilingSheet;
use App\Tests\Support\DossierFixtures;
use App\Tests\Support\SocialFilingFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Where the DSN of March 2026 stands, due on 15/04/2026 (lot 13, §§ 2.1 and 6.1): filed once, replaced until the 14th,
 * a rejection counting for nothing, and what changed in the dossier since the filing in force.
 */
final class MonthlyFilingSheetTest extends TestCase
{
    use SocialFilingFixtures;

    public function testAMonthNobodyFiledIsNotFiledWhateverTheDay(): void
    {
        foreach (['2026-04-01', '2026-04-15', '2026-04-16', '2026-12-31'] as $today) {
            $sheet = $this->sheet($today, []);
            self::assertSame(MonthlyFilingState::NotFiled, $sheet->state(), $today.': never « late » by itself.');
            self::assertNull($sheet->impediment(), $today);
            self::assertSame([], $sheet->changes());
        }
    }

    public function testWhatPeyraCannotBuildIsNotFiled(): void
    {
        self::assertSame('Aucun bulletin validé en mars 2026.', $this->sheet('2026-04-10', [], content: false)->impediment());
        self::assertSame('Validez d’abord les bulletins de : Martin Paul, Durand Léa.', $this->sheet('2026-04-10', [], missing: ['Martin Paul', 'Durand Léa'])->impediment());
        self::assertSame('La DSN de mars 2026 se dépose une fois le mois commencé et ses bulletins validés.', $this->sheet('2026-02-28', [])->impediment());
    }

    public function testAFilingIsReplacedUntilTheEveOfTheDueDate(): void
    {
        $filing = self::monthlyFiling(self::dossier(), '2026-04-02');
        $eve = $this->sheet('2026-04-14', [$filing]);
        self::assertSame(MonthlyFilingState::Filed, $eve->state());
        self::assertNull($eve->impediment());
        self::assertSame('2026-04-14', $eve->replaceableUntil()->format('Y-m-d'));

        self::assertSame('L’échéance est aujourd’hui : une erreur se corrige sur la paie d’avril 2026, et la DSN de ce mois-là la portera.', $this->sheet('2026-04-15', [$filing])->impediment());
        self::assertStringStartsWith('L’échéance du 15/04/2026 est passée : ', (string) $this->sheet('2026-04-16', [$filing])->impediment());
    }

    public function testTheLastAcceptedFilingIsInForceAndARejectionCountsForNothing(): void
    {
        $dossier = self::dossier();
        $rejected = self::monthlyFiling($dossier, '2026-04-01', 1, [SocialAnomalyCode::NirMissing]);
        self::assertFalse($rejected->isAccepted());
        self::assertSame(MonthlyFilingState::Rejected, $this->sheet('2026-04-20', [$rejected])->state());
        self::assertNull($this->sheet('2026-04-20', [$rejected])->impediment(), 'After the due date the month is still to file.');

        $first = self::monthlyFiling($dossier, '2026-04-02', 2);
        $second = self::monthlyFiling($dossier, '2026-04-03', 3, replaces: 'DSN-2026-000002');
        $failed = self::monthlyFiling($dossier, '2026-04-04', 4, [SocialAnomalyCode::ActivityCodeMissing], 'DSN-2026-000003');
        self::assertSame([SocialFilingType::Normal, SocialFilingType::Replace], [$first->getType(), $second->getType()]);
        $sheet = $this->sheet('2026-04-05', [$rejected, $first, $second, $failed]);
        self::assertSame($second, $sheet->current());
        self::assertSame($failed, $sheet->last());
        self::assertSame($second, $sheet->replacementOf($first));
        self::assertNull($sheet->replacementOf($second), 'A replacement that came back rejected replaces nothing.');
        self::assertSame(MonthlyFilingState::Filed, $sheet->state());

        self::assertSame(MonthlyFilingState::FiledLate, $this->sheet('2026-05-05', [self::monthlyFiling($dossier, '2026-05-01', 1, [SocialAnomalyCode::Late])])->state());
    }

    public function testMoreThanThreeMonthsAfter(): void
    {
        self::assertFalse($this->sheet('2026-07-15', [])->isTooLate());
        self::assertTrue($this->sheet('2026-07-16', [])->isTooLate());
    }

    public function testTheChangesSinceTheFiling(): void
    {
        $filed = self::filingContent([self::filed(), self::filed('S002', 'Bernard', '290116912304500')]);
        self::assertSame([], MonthlyFilingChanges::between($filed, MonthlyFilingContent::fromArray($this->throughJson($filed))), 'Read back from the database, the same content.');

        $today = self::filingContent([self::filed(tax: '80'), self::filed('S002', 'Bernard', '290116912304599')], '16.23Z');
        self::assertSame([
            '1 bulletin a changé depuis le dépôt : Martin Paul.',
            '1 fiche de salarié a changé depuis le dépôt : Bernard Paul.',
            'La fiche de la société ou de l’établissement a changé depuis le dépôt.',
        ], MonthlyFilingChanges::between($filed, $today));
        self::assertSame(['2 bulletins ont changé depuis le dépôt : Bernard Paul, Durand Paul.'], MonthlyFilingChanges::between($filed, self::filingContent([self::filed(), self::filed('S003', 'Durand', '195037511200100')])), 'One gone, one more.');

        $filing = self::monthlyFiling(self::dossier(), '2026-04-02', content: $filed);
        self::assertCount(3, (new MonthlyFilingSheet(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-04-05'), new \DateTimeImmutable('2026-04-15'), $today, [], [], [$filing], false))->changes());
    }

    private static function dossier(): Dossier
    {
        return new Dossier(DossierKind::Template, DossierFixtures::company(), new \DateTimeImmutable('2026-03-15'), null, null, new \DateTimeImmutable('2026-11-28'), null);
    }

    /** @return array<string, mixed> */
    private function throughJson(MonthlyFilingContent $content): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode(json_encode($content->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @param list<SocialFiling> $filings
     * @param list<string>       $missing
     */
    private function sheet(string $today, array $filings, bool $content = true, array $missing = []): MonthlyFilingSheet
    {
        return new MonthlyFilingSheet(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable($today), new \DateTimeImmutable('2026-04-15'), $content ? self::filingContent() : null, $missing, [], $filings, false);
    }
}
