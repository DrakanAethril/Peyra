<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\DossierFormatCatalog;
use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\BuildFormat;
use App\Service\Dossier\Build\Format\BuildShapeError;
use App\Service\Dossier\Build\Format\CatalogPart;
use App\Service\Dossier\Build\Format\ComputedByPeyra;
use App\Service\Dossier\Build\Format\FormatNodeKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The catalogue held to the format (conception § 17.3.8): its key lines are the keys the reader reads, both ways, with
 * their type, their « facultatif » and every value of a choice; every refusal code has its line; what Peyra computes is
 * cited; every example is read. (The fourth test of § 17.3.8, `format_guide` rendering each part byte for byte, comes
 * with the tool, step 10.12.).
 */
final class DossierFormatCatalogTest extends TestCase
{
    private const array TYPES = [
        'Object' => 'objet', 'Union' => 'objet', 'List' => 'liste', 'Map' => 'table', 'Text' => 'texte', 'Code' => 'code',
        'Amount' => 'montant', 'SignedAmount' => 'montant signé', 'Quantity' => 'quantité', 'Rate' => 'taux',
        'Date' => 'date', 'Month' => 'mois', 'Integer' => 'entier', 'Boolean' => 'booléen', 'Choice' => 'choix',
        'Account' => 'compte',
    ];

    /** @return iterable<string, array{CatalogPart}> */
    public static function keyedParts(): iterable
    {
        foreach (CatalogPart::cases() as $part) {
            if (!\in_array($part, [CatalogPart::Computed, CatalogPart::Refusals, CatalogPart::Classes], true)) {
                yield $part->value => [$part];
            }
        }
    }

    #[DataProvider('keyedParts')]
    public function testTheKeyLinesAreTheKeysTheReaderReads(CatalogPart $part): void
    {
        $lines = self::keyLines($part);
        $paths = BuildFormat::paths($part);

        self::assertSame([], array_values(array_diff(array_keys($paths), array_keys($lines))), 'Keys read and not documented.');
        self::assertSame([], array_values(array_diff(array_keys($lines), array_keys($paths))), 'Keys documented and not read.');

        $optional = BuildFormat::optionalPaths($part);
        foreach ($paths as $path => $node) {
            [$type, $line] = $lines[$path];
            self::assertSame(self::TYPES[$node->kind->name], $type[0], $path.' : type.');
            self::assertSame(\in_array($path, $optional, true), \in_array('facultatif', $type, true), $path.' : facultatif.');
            $choices = FormatNodeKind::Choice === $node->kind ? $node->choices : (FormatNodeKind::Choice === $node->item?->kind ? $node->item->choices : []);
            foreach ($choices as $choice) {
                self::assertStringContainsString('`'.$choice.'`', $line, $path.' : valeur permise.');
            }
        }
    }

    public function testEveryRefusalCodeHasItsLine(): void
    {
        preg_match_all('/^- `([a-z_.]+)` :/m', DossierFormatCatalog::part(CatalogPart::Refusals), $match);

        self::assertEqualsCanonicalizing(array_map(static fn (BuildRefusalCode $code): string => $code->value, BuildRefusalCode::cases()), $match[1]);
    }

    public function testWhatPeyraComputesIsCited(): void
    {
        $text = DossierFormatCatalog::part(CatalogPart::Computed);

        foreach ([...ComputedByPeyra::KEYS, ...ComputedByPeyra::OPENING_ROOTS, ...ComputedByPeyra::ENTRY_ROOTS] as $value) {
            self::assertStringContainsString('`'.$value.'`', $text);
        }
    }

    public function testTheExamplesRead(): void
    {
        $chunks = [
            [CatalogPart::Principles, BuildChunkKind::Payroll],
            [CatalogPart::Company, BuildChunkKind::Company],
            [CatalogPart::Opening, BuildChunkKind::Opening],
            [CatalogPart::Scenario, BuildChunkKind::Scenario],
            [CatalogPart::Operations, BuildChunkKind::Operations],
            [CatalogPart::Payroll, BuildChunkKind::Payroll],
            [CatalogPart::Missions, BuildChunkKind::Missions],
            [CatalogPart::OperationKinds, BuildChunkKind::Operations],
        ];
        foreach ($chunks as [$part, $kind]) {
            self::assertSame($kind, BuildDocumentReader::read(self::example($part))->kind, $part->value);
        }

        $mission = BuildDocumentReader::mission(json_decode(self::example(CatalogPart::Gestures), true, flags: \JSON_THROW_ON_ERROR));
        self::assertCount(7, $mission->answer);

        try {
            BuildDocumentReader::read(self::example(CatalogPart::Computed));
            self::fail('The example of « Ce que Peyra calcule » is refused.');
        } catch (BuildShapeError $error) {
            self::assertSame(BuildRefusalCode::ComputedKey, $error->refusal);
        }

        $refusal = json_decode(self::example(CatalogPart::Refusals), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($refusal);
        self::assertIsArray($refusal['refused']);
        self::assertSame(['chunk', 'path', 'code', 'message', 'fix'], array_keys($refusal['refused']));
        self::assertIsString($refusal['refused']['code']);
        self::assertNotNull(BuildRefusalCode::tryFrom($refusal['refused']['code']));

        // « Classes » shows a line of `class_progress`, keyed as McpClasses writes it.
        $line = json_decode(self::example(CatalogPart::Classes), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($line);
        self::assertSame(['student', 'copy', 'state', 'blockedMinutes', 'submittedAt', 'late', 'tasks', 'lastActiveAt', 'gaps', 'decided'], array_keys($line));
    }

    public function testAllIsEveryPartInOrder(): void
    {
        self::assertSame(implode("\n", array_map(DossierFormatCatalog::part(...), CatalogPart::cases())), DossierFormatCatalog::all());
        self::assertStringContainsString('## Classes', DossierFormatCatalog::all());
        self::assertStringContainsString('hors d’une construction', DossierFormatCatalog::part(CatalogPart::Missions));
    }

    /**
     * The key lines of a part, « - `chemin` (type, …) : … », their continuation lines joined.
     *
     * @return array<string, array{list<string>, string}>
     */
    private static function keyLines(CatalogPart $part): array
    {
        $text = explode('Exemple :', DossierFormatCatalog::part($part))[0];
        $lines = [];
        $current = null;
        foreach (explode("\n", $text) as $row) {
            if (1 === preg_match('/^- `([^`]+)` \(([^)]*)\) : /', $row, $match)) {
                self::assertArrayNotHasKey($match[1], $lines, $match[1].' : documenté deux fois.');
                $current = $match[1];
                $lines[$current] = [explode(', ', $match[2]), $row];
            } elseif (null !== $current && str_starts_with($row, '  ')) {
                $lines[$current][1] .= ' '.trim($row);
            } else {
                $current = null;
            }
        }

        return $lines;
    }

    private static function example(CatalogPart $part): string
    {
        return DossierFormatCatalog::example($part);
    }
}
