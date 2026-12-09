<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Validation;

use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use App\Service\Shared\Referential\Referential;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\TestCase;

/**
 * The January of Menuiserie Vasseur (plan/donnees/demo, operations-2026.md § 2) written again in `peyra-dossier/1`
 * (steps 10.4a and 10.4b): a third party's SIREN in 999, no French VAT number, the finished goods out of the stock, the
 * payroll of December 2025 and January 2026 under IDCC 3222 (without the dossier's own complementary health, which the
 * format does not carry), and the April mission of mission.yaml moved to early February. Each chunk is accepted against
 * the reference charts Peyra ships, and the preview of the opening gives the accumulated depreciation of the opening
 * balance at 31/12/2025 from the fiches alone and the social debts of December from the payroll's engine.
 */
final class BuildVasseurJanuaryTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    private const string CORPUS = __DIR__.'/../../../../Fixtures/Build/vasseur-janvier/';

    private const array ORDER = ['societe', 'ouverture', 'scenario', 'operations-2026-01', 'paie-2026-01', 'missions'];

    public function testEachChunkIsAccepted(): void
    {
        $accepted = [];
        foreach (self::ORDER as $file) {
            $result = (new BuildValidator())->validate(self::text($file), self::references()->withConstruction($accepted, \count($accepted)));
            self::assertTrue($result->isAccepted(), $file.' : '.json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE));
            $accepted[] = $result->document ?? throw new \LogicException('Accepted.');
        }
    }

    public function testTheOpeningDerivesTheDepreciationAndTheLoanOfTheBalance(): void
    {
        $preview = self::preview('ouverture');

        $depreciation = Money::zero();
        $gross = Money::zero();
        foreach ($preview->derived as $line) {
            if (str_starts_with($line['account'], '28')) {
                $depreciation = $depreciation->plus($line['credit'])->minus($line['debit']);
            } elseif (str_starts_with($line['account'], '2')) {
                $gross = $gross->plus($line['debit'])->minus($line['credit']);
            }
        }
        // ouverture-2026.yaml: gross 225 200,00, depreciation 117 034,42 (I05's fiscal declining plan stays in 145000).
        self::assertSame('117034.42', (string) $depreciation->toDecimal());
        self::assertSame('225200.00', (string) $gross->toDecimal());
        self::assertSame('-43014.96', (string) $preview->derivedBalance('281540')?->toDecimal());
        self::assertSame('-33841.67', (string) $preview->derivedBalance('281820')?->toDecimal());
        // E0001 released on 30/06/2023, due on the last day of each month from 31/07/2023: thirty installments paid.
        self::assertSame('-21022.29', (string) $preview->derivedBalance('164100')?->toDecimal());
        // The stocks by account (310000, 321000) and their impairment (391000), work in progress and finished goods given:
        // ouverture-2026.yaml's. What is carried is the payroll's difference alone: the social debts of December are the
        // engine's (11 663,42), ouverture-2026.yaml's 11 713,97 and its complementary health 504,00 (437200: the format
        // has no rubrique of the dossier's own) - 554,55 to the credit.
        self::assertSame('41352.18', (string) $preview->derivedBalance('310000')?->toDecimal());
        self::assertSame('4953.10', (string) $preview->derivedBalance('321000')?->toDecimal());
        self::assertSame('-1150.00', (string) $preview->derivedBalance('391000')?->toDecimal());
        self::assertSame(['account' => '110000', 'debit' => '0.00', 'credit' => '554.55'], $preview->toArray()['balancing']);
    }

    /**
     * The payroll of December 2025 replayed by the payroll's engine: the gross of the ten payslips is ouverture-2026.yaml's
     * (23 255,84), and the social debts at 31/12 are the engine's. ouverture-2026.yaml's (8 756,92, 2 014,58, 58,88,
     * 883,59: 11 713,97) come from a script it says is to be replaced by the engine (`verified: false`), which also counted
     * the health contribution: its employer half enters the CSG base and the taxable net, which the engine here does not
     * see. 11 713,97 + 504,00 - 11 663,42 = 554,55 is the balancing above.
     */
    public function testTheOpeningOwesTheSocialDebtsOfDecember(): void
    {
        $preview = self::preview('ouverture');

        $gross = Money::zero();
        foreach ($preview->payslips as $payslip) {
            $gross = $gross->plus($payslip['gross']);
        }
        self::assertSame('23255.84', (string) $gross->toDecimal());
        self::assertCount(10, $preview->payslips);
        self::assertSame('-8711.55', (string) $preview->derivedBalance('431000')?->toDecimal());
        self::assertSame('-2014.60', (string) $preview->derivedBalance('437100')?->toDecimal());
        self::assertSame('-58.88', (string) $preview->derivedBalance('437300')?->toDecimal());
        self::assertSame('-878.39', (string) $preview->derivedBalance('442100')?->toDecimal());
        self::assertNull($preview->derivedBalance('437200'));
    }

    public function testThePiecesOfJanuary(): void
    {
        $pieces = [];
        foreach (self::preview('operations-2026-01')->toArray()['pieces'] as $piece) {
            $pieces[$piece['number']] = [$piece['excluding_tax'], $piece['vat'], $piece['including_tax']];
        }

        // operations-2026.md § 2.1: the Scierie's invoice with its discount and its carriage, the 4 % discount of
        // FV-2026-0003, the intracommunity delivery without VAT, CadWood's self-assessed service at no VAT, the credit note.
        self::assertSame(['3465.10', '693.02', '4158.12'], $pieces['FA-2601-0012']);
        self::assertSame(['10683.40', '2136.68', '12820.08'], $pieces['FV03']);
        self::assertSame(['7940.00', '0.00', '7940.00'], $pieces['FV06']);
        self::assertSame(['267.00', '0.00', '267.00'], $pieces['CW-INV-260102']);
        self::assertSame(['9720.00', '972.00', '10692.00'], $pieces['FV02']);
        self::assertSame(['132.48', '26.50', '158.98'], $pieces['AV01']);
    }

    private static function preview(string $file): BuildPreview
    {
        $accepted = array_map(
            static fn (string $previous): BuildDocument => BuildDocumentReader::read(self::text($previous)),
            \array_slice(self::ORDER, 0, (int) array_search($file, self::ORDER, true)),
        );
        $result = (new BuildValidator())->validate(self::text($file), self::references()->withConstruction($accepted, \count($accepted)));

        return $result->preview ?? throw new \LogicException($file.' : '.json_encode($result->refusal?->toArray(), \JSON_UNESCAPED_UNICODE));
    }

    /** The reference charts Peyra ships, read as BuildReferencesReader reads them. */
    private static function references(): BuildReferences
    {
        $charts = [];
        foreach ((new ReferenceCharts(__DIR__.'/../../../../../fixtures/pcg'))->all() as $chart) {
            $charts[] = ['from' => $chart->appliesFrom, 'accounts' => array_map(static fn ($account): string => str_pad($account->number, 6, '0'), $chart->copiedAccounts())];
        }

        $agreement = self::agreement();
        $plan = PayrollPlanFile::readStandard(__DIR__.'/../../../../../fixtures/payroll/standard-plan.yaml');

        return new BuildReferences(
            $charts,
            [2025, 2026],
            ['3222' => $agreement->getLevelCodes()],
            array_map(static fn ($activity): string => $activity->code, (new Referential(__DIR__.'/../../../../../config/referential/bts-cg.yaml'))->activities()),
            array_map(static fn (array $item): string => $item['draft']->code, $plan['items']),
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            self::regulatoryAt(...),
            payrollPlan: $plan,
            collectiveAgreements: ['3222' => $agreement],
        );
    }

    private static function regulatoryAt(\DateTimeImmutable $day): RegulatorySnapshot
    {
        /** @var array<string, RegulatorySnapshot> $snapshots */
        static $snapshots = [];

        return $snapshots[$day->format('Y-m-d')] ??= self::withAgreement($day->format('Y-m-d'));
    }

    private static function text(string $file): string
    {
        return (string) file_get_contents(self::CORPUS.$file.'.json');
    }
}
