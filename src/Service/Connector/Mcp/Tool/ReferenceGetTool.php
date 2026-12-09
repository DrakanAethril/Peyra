<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpReferences;

/** `reference_get`: the references a document is checked against, read by the same readers as the screens. */
final readonly class ReferenceGetTool implements McpTool
{
    public function __construct(private McpReferences $references)
    {
    }

    public function name(): string
    {
        return 'reference_get';
    }

    public function title(): string
    {
        return 'Références de Peyra';
    }

    public function description(): string
    {
        return 'Lit une référence que le validateur de Peyra connaît, pour écrire des faits qu’il acceptera : `chart` (comptes du plan de référence à la date d’ouverture de l’exercice, `filter` = racine), `vat_rates` (taux de TVA à une date), `regulatory` (SMIC, plafonds, durées maximales… à une date, `filter` = morceau de clé), `agreements` (conventions du catalogue), `agreement_levels` (niveaux et minima de la convention `filter` = IDCC, à une date), `payroll_items` (rubriques du plan de paie standard), `referential` (activités du BTS CG, `filter` = processus P1 à P7), `modules` (modules de mission), `fiction_rules` (ce qui rend un identifiant fictif). Les listes longues se lisent par `page`.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['what'],
            'properties' => [
                'what' => ['type' => 'string', 'enum' => McpReferences::WHAT, 'description' => 'La liste demandée.'],
                'date' => ['type' => 'string', 'description' => 'Un jour « AAAA-MM-JJ » : obligatoire pour `chart`, `vat_rates`, `regulatory` et `agreement_levels`.'],
                'filter' => ['type' => 'string', 'description' => 'Restreint la liste (racine de compte, morceau de clé, IDCC, processus) selon `what`.'],
                'page' => ['type' => 'integer', 'description' => 'Page d’une liste longue, à partir de 1.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        return McpToolResult::data($this->references->read(
            $call->requiredString('what'),
            $call->optionalDate('date'),
            trim($call->arguments->string('filter')),
            $call->page(),
        ));
    }
}
