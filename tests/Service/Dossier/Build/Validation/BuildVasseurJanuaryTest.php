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
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/**
 * The January of Menuiserie Vasseur (plan/donnees/demo, operations-2026.md § 2) written again in `peyra-dossier/1`
 * (step 10.4a): a third party's SIREN in 999, no French VAT number, the finished goods out of the stock, the payroll left
 * to 10.4b. Each chunk is accepted against the reference charts Peyra ships, and the preview of the opening gives the
 * accumulated depreciation of the opening balance at 31/12/2025 from the fiches alone.
 */
final class BuildVasseurJanuaryTest extends TestCase
{
    use VatFixture;

    private const string CORPUS = __DIR__.'/../../../../Fixtures/Build/vasseur-janvier/';

    private const array ORDER = ['societe', 'ouverture', 'scenario', 'operations-2026-01'];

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
        // What the format cannot derive yet is carried: work in progress 11 940,00 and finished goods 7 847,80 (no
        // production operation), less their impairment 1 150,00, less the social debts of December 12 217,97 (10.4b).
        self::assertSame(['account' => '110000', 'debit' => '6419.83', 'credit' => '0.00'], $preview->toArray()['balancing']);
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

        return new BuildReferences(
            $charts,
            [2025, 2026],
            [],
            [],
            [],
            BuildReferencesReader::phoneRoots(__DIR__.'/../../../../../config/build/fiction.yaml'),
            self::regulatoryAt(...),
        );
    }

    private static function regulatoryAt(\DateTimeImmutable $day): RegulatorySnapshot
    {
        /** @var array<string, RegulatorySnapshot> $snapshots */
        static $snapshots = [];

        return $snapshots[$day->format('Y-m-d')] ??= self::regulatoryOn($day->format('Y-m-d'));
    }

    private static function text(string $file): string
    {
        return (string) file_get_contents(self::CORPUS.$file.'.json');
    }
}
