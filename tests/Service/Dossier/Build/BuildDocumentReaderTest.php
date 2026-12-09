<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\BuildShapeError;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading one chunk of `peyra-dossier/1` (conception § 17.3, step 10.2): the corpus `mini` reads into its typed chunks,
 * and a document is refused at its shape, whole, with the path of its first fault.
 */
final class BuildDocumentReaderTest extends TestCase
{
    private const string MINI = __DIR__.'/../../../Fixtures/Build/mini/';

    public function testTheMiniCorpusReads(): void
    {
        $company = $this->chunk('societe.json');
        self::assertSame(BuildChunkKind::Company, $company->kind);
        self::assertInstanceOf(CompanyChunk::class, $company->chunk);
        self::assertSame('99930012500017', $company->chunk->company->company->getSiret());
        self::assertCount(2, $company->chunk->thirdParties->drafts);
        self::assertCount(2, $company->chunk->articles);
        self::assertCount(6, $company->chunk->chart->journals);
        self::assertNotNull($company->notes);

        $opening = $this->chunk('ouverture.json')->chunk;
        self::assertInstanceOf(OpeningChunk::class, $opening);
        self::assertCount(2, $opening->employees->employees);
        self::assertNotNull($opening->payroll);
        self::assertCount(4, $opening->opening->records('lines'));

        self::assertSame(BuildChunkKind::Scenario, $this->chunk('scenario.json')->kind);

        $kinds = [BuildOperationKind::Purchase, BuildOperationKind::Sale, BuildOperationKind::Settlement, BuildOperationKind::Bank];
        foreach (['operations-2026-01.json' => $kinds, 'operations-2026-02.json' => [...$kinds, BuildOperationKind::Bank]] as $file => $expected) {
            $operations = $this->chunk($file)->chunk;
            self::assertInstanceOf(OperationsChunk::class, $operations);
            self::assertSame($expected, array_map(static fn ($operation) => $operation->kind, $operations->operations));
        }

        $january = $this->chunk('paie-2026-01.json')->chunk;
        self::assertInstanceOf(PayrollChunk::class, $january);
        self::assertSame(['quantity.3000' => '4'], $january->months[0]['typed']['S002']);
        $february = $this->chunk('paie-2026-02.json')->chunk;
        self::assertInstanceOf(PayrollChunk::class, $february);
        self::assertSame('S002', $february->terms[0]['number']);

        $missions = $this->chunk('missions.json')->chunk;
        self::assertInstanceOf(MissionsChunk::class, $missions);
        $mission = $missions->missions[0];
        self::assertCount(2, $mission->pieces);
        self::assertSame('12,5', $mission->pieces[0]->lines[0]['quantity'] ?? null);
        self::assertSame(BuildGestureKind::ProcessPieces, $mission->answer[0]->kind);
    }

    /** @return iterable<string, array{string, BuildRefusalCode, string}> */
    public static function refusals(): iterable
    {
        yield 'not JSON' => ['{"format": "peyra-dossier/1",', BuildRefusalCode::Json, ''];
        yield 'not an object' => ['[1, 2]', BuildRefusalCode::NotObject, ''];
        yield 'no format' => ['{"chunk": "societe"}', BuildRefusalCode::MissingKey, 'format'];
        yield 'another format' => ['{"format": "sage/1", "chunk": "societe"}', BuildRefusalCode::FormatUnknown, 'format'];
        yield 'a version to come' => ['{"format": "peyra-dossier/2", "chunk": "societe"}', BuildRefusalCode::VersionUnknown, 'format'];
        yield 'no chunk' => ['{"format": "peyra-dossier/1"}', BuildRefusalCode::MissingKey, 'chunk'];
        yield 'an unknown chunk' => ['{"format": "peyra-dossier/1", "chunk": "bilan"}', BuildRefusalCode::ChunkUnknown, 'chunk'];
    }

    #[DataProvider('refusals')]
    public function testTheEnvelopeIsRefusedWithItsPath(string $json, BuildRefusalCode $code, string $path): void
    {
        $error = $this->refusal($json);
        self::assertSame($code, $error->refusal);
        self::assertSame($path, $error->path);
    }

    public function testAnUnknownKeyNamesTheClosestOne(): void
    {
        $error = $this->refusal($this->changed('societe.json', static function (array &$document): void {
            $document['company']['denominaton'] = $document['company']['denomination'];
            unset($document['company']['denomination']);
        }));

        self::assertSame(BuildRefusalCode::UnknownKey, $error->refusal);
        self::assertSame('company.denominaton', $error->path);
        self::assertStringContainsString('« denomination »', $error->getMessage());
    }

    public function testANumericAmountIsRefused(): void
    {
        $error = $this->refusal($this->changed('operations-2026-01.json', static function (array &$document): void {
            $document['operations'][0]['lines'][0]['price'] = 18.5;
        }));

        self::assertSame(BuildRefusalCode::AmountNotText, $error->refusal);
        self::assertSame('operations[0].lines[0].price', $error->path);
    }

    /** A well-written code too long says its limit (recette 10.17: « avril-achats » refused as « not a code »). */
    public function testACodeTooLongSaysItsLimit(): void
    {
        $error = $this->refusal($this->changed('missions.json', static function (array &$document): void {
            $document['missions'][0]['key'] = 'avril-achats';
        }));

        self::assertSame(BuildRefusalCode::CodeFormat, $error->refusal);
        self::assertSame('missions[0].key', $error->path);
        self::assertStringContainsString('a 12 caractères : ce code en prend 10 au plus', $error->getMessage());
    }

    public function testATotalIsComputedByPeyra(): void
    {
        $error = $this->refusal($this->changed('operations-2026-01.json', static function (array &$document): void {
            $document['operations'][0]['total_ttc'] = '780.68';
        }));

        self::assertSame(BuildRefusalCode::ComputedKey, $error->refusal);
        self::assertSame('operations[0].total_ttc', $error->path);
        self::assertStringContainsString('Peyra calcule', $error->getMessage());
    }

    public function testTheVatNumberIsComputedByPeyra(): void
    {
        $error = $this->refusal($this->changed('societe.json', static function (array &$document): void {
            $document['company']['vat_number'] = 'FR00999300125';
        }));

        self::assertSame(BuildRefusalCode::ComputedKey, $error->refusal);
        self::assertSame('company.vat_number', $error->path);
    }

    public function testAnOpeningLineOnADerivedAccountIsRefused(): void
    {
        $error = $this->refusal($this->changed('ouverture.json', static function (array &$document): void {
            $document['opening']['lines'][] = ['account' => '281540', 'credit' => '7200.00'];
        }));

        self::assertSame(BuildRefusalCode::ComputedAccount, $error->refusal);
        self::assertSame('opening.lines[4].account', $error->path);
    }

    public function testAPeriodOfMoreThanThreeMonthsIsRefused(): void
    {
        $error = $this->refusal($this->changed('operations-2026-01.json', static function (array &$document): void {
            $document['period']['to'] = '2026-04-01';
        }));

        self::assertSame(BuildRefusalCode::PeriodTooLong, $error->refusal);
        self::assertSame('period', $error->path);
    }

    public function testAQuarterIsAllowed(): void
    {
        $document = BuildDocumentReader::read($this->changed('operations-2026-01.json', static function (array &$document): void {
            $document['period']['to'] = '2026-03-31';
        }));

        self::assertSame(BuildChunkKind::Operations, $document->kind);
    }

    public function testATooLargeDocumentIsRefused(): void
    {
        self::assertSame(BuildRefusalCode::TooLarge, $this->refusal(str_repeat(' ', 1_048_577))->refusal);
    }

    public function testAMissionReadsAlone(): void
    {
        $document = json_decode($this->file('missions.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['missions']);

        $mission = BuildDocumentReader::mission($document['missions'][0]);

        self::assertSame('mars', $mission->sheet->text('key'));
    }

    private function chunk(string $file): BuildDocument
    {
        return BuildDocumentReader::read($this->file($file));
    }

    private function file(string $file): string
    {
        $json = file_get_contents(self::MINI.$file);
        self::assertIsString($json);

        return $json;
    }

    /** @param callable(array<mixed>&): void $change */
    private function changed(string $file, callable $change): string
    {
        $document = json_decode($this->file($file), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $change($document);

        return json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    private function refusal(string $json): BuildShapeError
    {
        try {
            BuildDocumentReader::read($json);
        } catch (BuildShapeError $error) {
            return $error;
        }
        self::fail('The document was read.');
    }
}
