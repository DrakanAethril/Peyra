<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Entity\Mission\SageDeposit;
use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;
use App\Service\Mission\Sage\SageCorrespondenceBoard;
use App\Service\Mission\Sage\SageDecision;
use PHPUnit\Framework\TestCase;

/**
 * « Correspondances Sage » read from the reports of the latest deposits (step 8.5): one line per
 * code met with the rule's proposal and how many deposits use it, the teacher's decision beside it,
 * and how many deposits would read otherwise if made again - cases written by hand.
 *
 * @phpstan-import-type DepositReport from SageDeposit
 */
final class SageCorrespondenceBoardTest extends TestCase
{
    public function testOneLinePerCodeWithTheDepositsThatUseIt(): void
    {
        $reading = SageCorrespondenceBoard::of([
            self::report([
                self::code('journal', 'AC', 'Achats', 'same_type', 'ACH', 'same_type', 'ACH'),
                self::code('account', '60140000', 'Achats bois', 'same_root', '601400', 'same_root', '601400'),
                self::code('third_party', 'SCIEHF', 'Scierie Haut Forez', 'created', 'F0007', 'created', 'F0007'),
            ]),
            self::report([
                self::code('account', '60140000', 'Achats bois', 'same_root', '601400', 'same_root', '601400'),
                self::code('account', '607000', 'Marchandises', 'same_code', '607000', 'same_code', '607000'),
            ]),
            self::report([]),
        ], []);

        // Accounts first, then third parties, then journals; each by code.
        self::assertSame(['60140000', '607000', 'SCIEHF', 'AC'], array_map(static fn ($line): string => $line->code, $reading->lines));
        $wood = $reading->lines[0];
        self::assertSame(2, $wood->deposits);
        self::assertSame(SageMatch::SameRoot, $wood->rule);
        self::assertSame('601400', $wood->ruleTarget);
        self::assertNull($wood->decision);
        self::assertSame(1, $reading->lines[2]->deposits);
        self::assertCount(2, $reading->of(SageCodeKind::Account));
        self::assertSame(0, $reading->stale);
    }

    public function testADecisionNotYetAppliedMakesTheDepositsThatMeetItStale(): void
    {
        $created = self::code('third_party', 'SCIEHF', 'Scierie Haut Forez', 'created', 'F0007', 'created', 'F0007');
        $reports = [
            self::report([$created, self::code('journal', 'AC', 'Achats', 'same_type', 'ACH', 'same_type', 'ACH')]),
            self::report([self::code('journal', 'AC', 'Achats', 'same_type', 'ACH', 'same_type', 'ACH')]),
            self::report([$created]),
        ];
        $reading = SageCorrespondenceBoard::of($reports, [new SageDecision(SageCodeKind::ThirdParty, 'SCIEHF', 'F0001')]);

        self::assertSame(2, $reading->stale, 'The two deposits that carry SCIEHF would read otherwise.');
        self::assertSame('F0001', $reading->of(SageCodeKind::ThirdParty)[0]->decision);
        self::assertSame('F0007', $reading->of(SageCodeKind::ThirdParty)[0]->ruleTarget, 'The rule is shown as if nothing were imposed.');
    }

    public function testADecisionAlreadyAppliedOrGivenBackToTheRule(): void
    {
        $applied = self::code('third_party', 'SCIEHF', 'Scierie Haut Forez', 'created', 'F0007', 'decided', 'F0001');
        $decision = [new SageDecision(SageCodeKind::ThirdParty, 'SCIEHF', 'F0001')];
        self::assertSame(0, SageCorrespondenceBoard::of([self::report([$applied])], $decision)->stale, 'Read with the decision of today.');
        self::assertSame(1, SageCorrespondenceBoard::of([self::report([$applied])], [])->stale, 'Given back to the rule: the deposit read with it reads otherwise.');
        self::assertSame(1, SageCorrespondenceBoard::of([self::report([$applied])], [new SageDecision(SageCodeKind::ThirdParty, 'SCIEHF', 'F0002')])->stale, 'Imposed elsewhere.');
    }

    public function testAReportWithoutCodesIsNotCounted(): void
    {
        $old = self::report([]);
        unset($old['codes']);
        $reading = SageCorrespondenceBoard::of([$old], [new SageDecision(SageCodeKind::Account, '607000', '607000')]);

        self::assertSame([], $reading->lines);
        self::assertSame(0, $reading->stale);
    }

    /**
     * @param list<array{kind: string, code: string, label: string, rule: string, ruleTarget: ?string, applied: string, appliedTarget: ?string}> $codes
     *
     * @return DepositReport
     */
    private static function report(array $codes): array
    {
        return ['written' => 0, 'present' => 0, 'absent' => 0, 'setAside' => [], 'created' => ['accounts' => [], 'thirdParties' => [], 'journals' => []], 'codes' => $codes, 'ignoredZones' => [], 'regrouped' => false, 'separator' => 'tabulation', 'encoding' => 'UTF-8'];
    }

    /** @return array{kind: string, code: string, label: string, rule: string, ruleTarget: ?string, applied: string, appliedTarget: ?string} */
    private static function code(string $kind, string $code, string $label, string $rule, ?string $ruleTarget, string $applied, ?string $appliedTarget): array
    {
        return ['kind' => $kind, 'code' => $code, 'label' => $label, 'rule' => $rule, 'ruleTarget' => $ruleTarget, 'applied' => $applied, 'appliedTarget' => $appliedTarget];
    }
}
