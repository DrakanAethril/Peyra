<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Dossier\Build\DossierFormatCatalog;
use App\Service\Dossier\Build\Format\BuildFormat;
use App\Service\Dossier\Build\Format\CatalogPart;

/**
 * `format_guide`: the catalogue of `peyra-dossier/1` (conception § 17.3.8), one part at a time, each rendered **byte for
 * byte** as DossierFormatCatalog::part() writes it, after the connector's introduction. The whole catalogue weighs more
 * than an answer may (30 Ko): `part: all` gives the principles and the list of the parts to ask for, one by one.
 */
final readonly class FormatGuideTool implements McpTool
{
    public const string ALL = 'all';

    public function name(): string
    {
        return 'format_guide';
    }

    public function title(): string
    {
        return 'Guide du format des dossiers';
    }

    public function description(): string
    {
        return 'Donne le format '.BuildFormat::current().' d’un dossier de société, tiré du catalogue de Peyra : une partie par appel (`principes` d’abord, puis la partie du morceau que tu prépares ; `all` donne les principes et la liste des parties). À lire et à respecter à la lettre avant d’écrire un morceau : ce que Peyra refuse y est dit.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'part' => [
                    'type' => 'string',
                    'enum' => [self::ALL, ...array_map(static fn (CatalogPart $part): string => $part->value, CatalogPart::cases())],
                    'description' => 'La partie du catalogue. `all` : les principes et la liste des parties (le catalogue entier ne tient pas en une réponse).',
                ],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $asked = trim($call->arguments->string('part', self::ALL));
        if (self::ALL === $asked || '' === $asked) {
            return McpToolResult::text(self::introduction()."\n\n".DossierFormatCatalog::part(CatalogPart::Principles)."\n".self::index());
        }
        $part = CatalogPart::tryFrom($asked) ?? throw new McpToolException(\sprintf('Partie inconnue « %s » : %s.', $asked, implode(', ', [self::ALL, ...array_map(static fn (CatalogPart $part): string => $part->value, CatalogPart::cases())])));

        return McpToolResult::text(self::introduction()."\n\n".DossierFormatCatalog::part($part));
    }

    /** What the connector says before a part: where it comes from and how to use it. */
    public static function introduction(): string
    {
        return 'Guide du format '.BuildFormat::current().' de Peyra (catalogue de Peyra, source unique du validateur). Tu inventes les faits, Peyra calcule le reste ; un morceau refusé n’écrit rien. Appelle `format_guide` avec la partie du morceau que tu prépares avant de l’écrire.';
    }

    /** The parts to ask for, after the principles. */
    private static function index(): string
    {
        $lines = ['## Les parties du catalogue', '', 'Demande-les une à une avec `format_guide` (`part`) :', ''];
        foreach (CatalogPart::cases() as $part) {
            if (CatalogPart::Principles !== $part) {
                $lines[] = '- `'.$part->value.'` : '.DossierFormatCatalog::title($part);
            }
        }

        return implode("\n", $lines)."\n";
    }
}
