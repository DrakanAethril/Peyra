<?php

declare(strict_types=1);

namespace App\Tests\Service\Connector\Mcp;

use App\Entity\Identity\User;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Service\Connector\Mcp\McpInstructions;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Prompt\CreateDossierPrompt;
use App\Service\Connector\Mcp\Tool\FormatGuideTool;
use App\Service\Dossier\Build\DossierFormatCatalog;
use App\Service\Dossier\Build\Format\CatalogPart;
use App\Service\Shared\JsonRequestPayload;
use PHPUnit\Framework\TestCase;

/**
 * The fourth test that holds the catalogue to the connector (conception § 17.3.8): `format_guide` and the prompt
 * `creer_dossier` render every part of DossierFormatCatalog byte for byte, and the instructions name the parts the
 * catalogue has - so a format that diverged between the text the model reads and the validator cannot hide in a copy.
 */
final class CatalogServedTest extends TestCase
{
    public function testFormatGuideRendersEachPartByteForByte(): void
    {
        $tool = new FormatGuideTool();
        foreach (CatalogPart::cases() as $part) {
            $text = $tool->call($this->call(['part' => $part->value]))->content[0]['text'];

            self::assertSame(FormatGuideTool::introduction()."\n\n".DossierFormatCatalog::part($part), $text, $part->value);
            self::assertLessThanOrEqual(McpToolResult::LIMIT, \strlen($text), $part->value.' tient sous 30 Ko');
        }
    }

    public function testAllGivesThePrinciplesAndTheListOfTheOtherParts(): void
    {
        $text = (new FormatGuideTool())->call($this->call([]))->content[0]['text'];

        self::assertStringContainsString(DossierFormatCatalog::part(CatalogPart::Principles), $text);
        foreach (CatalogPart::cases() as $part) {
            if (CatalogPart::Principles !== $part) {
                self::assertStringContainsString('- `'.$part->value.'` : '.DossierFormatCatalog::title($part), $text);
            }
        }
        self::assertLessThanOrEqual(McpToolResult::LIMIT, \strlen($text));
    }

    public function testThePromptCarriesTheWholeCatalogueExactly(): void
    {
        $text = (new CreateDossierPrompt())->render(['secteur' => 'boulangerie']);

        self::assertStringContainsString(DossierFormatCatalog::all(), $text);
        foreach (CatalogPart::cases() as $part) {
            self::assertStringContainsString(DossierFormatCatalog::part($part), $text, $part->value);
        }
        self::assertStringContainsString('- secteur : boulangerie', $text);
        self::assertStringContainsString('Rien n’est encore décidé', (new CreateDossierPrompt())->render([]));
    }

    public function testTheInstructionsNameEveryPartOfTheCatalogue(): void
    {
        $text = McpInstructions::text();

        foreach (CatalogPart::cases() as $part) {
            self::assertStringContainsString('`'.$part->value.'`', $text);
        }
        self::assertStringNotContainsString('{parts}', $text);
    }

    /** @param array<string, string> $arguments */
    private function call(array $arguments): McpToolCall
    {
        $user = new User('uid:essai', 'essai', 'Essai', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-12-09'));

        return new McpToolCall($user, null, JsonRequestPayload::fromArray($arguments), new \DateTimeImmutable('2026-12-09'));
    }
}
