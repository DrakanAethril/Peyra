<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Identity\User;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\TemplateShelf;
use App\Repository\Dossier\DossierBuildRepository;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Connector\Mcp\Reading\McpPage;
use App\Service\Dossier\Library\TemplateCard;
use App\Service\Dossier\Library\TemplateLibrary;

/**
 * `template_list`: the dossiers modèles the teacher reads, by shelf - the ones `TemplateLibrary::cards()` shows them
 * (conception § 17.7.3) - and, on `building`, their constructions not yet published.
 */
final readonly class TemplateListTool implements McpTool
{
    private const array SHELVES = ['mine', 'building', 'shared', 'common'];

    public function __construct(
        private TemplateLibrary $library,
        private DossierBuildRepository $builds,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'template_list';
    }

    public function title(): string
    {
        return 'Dossiers modèles';
    }

    public function description(): string
    {
        return 'Liste les dossiers modèles de l’enseignant : `mine` (les siens), `building` (ses constructions pas encore publiées), `shared` (partagés avec lui par des collègues), `common` (la bibliothèque fournie). Chaque ligne donne le `templateId`, le titre, la société, la date du dossier, l’état de la construction « Avec Claude » (`buildState`, `buildId`) et le lien Peyra. Sert à reprendre une construction dans une conversation nouvelle (`dossier_get`, vue `summary`).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'shelf' => ['type' => 'string', 'enum' => self::SHELVES, 'description' => 'Le rayon (`mine` par défaut).'],
                'page' => ['type' => 'integer', 'description' => 'Page, à partir de 1.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $shelf = trim($call->arguments->string('shelf', 'mine'));
        $rows = match ($shelf) {
            'mine' => $this->cards($call->user, TemplateShelf::Mine),
            'shared' => $this->cards($call->user, TemplateShelf::Shared),
            'common' => $this->cards($call->user, TemplateShelf::Common),
            'building' => $this->building($call->user),
            default => throw new McpToolException(\sprintf('Rayon inconnu « %s » : %s.', $shelf, implode(', ', self::SHELVES))),
        };

        return McpToolResult::data(['shelf' => $shelf, ...McpPage::of($rows, $call->page())]);
    }

    /** @return list<array<string, mixed>> */
    private function cards(User $teacher, TemplateShelf $shelf): array
    {
        $rows = [];
        foreach ($this->library->cards($teacher) as $card) {
            if ($card->shelf === $shelf) {
                $rows[] = $this->row($card);
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function building(User $teacher): array
    {
        $rows = [];
        foreach ($this->builds->findBy(['author' => $teacher], ['id' => 'DESC']) as $build) {
            if (DossierBuildState::Published === $build->getState()) {
                continue;
            }
            $template = $build->getTemplate();
            $rows[] = $this->line($template->getId(), $template->getLibraryTitle(), $template->getName(), $template->getDossierDate(), $build->getState(), $build->getId(), $this->links->build($build));
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function row(TemplateCard $card): array
    {
        $template = $card->template;
        $build = $this->builds->findOneByTemplate($template);

        return $this->line($template->getId(), $template->getLibraryTitle(), $template->getName(), $template->getDossierDate(), $build?->getState(), $build?->getId(), null === $build || null === $template->getBuildState() ? $this->links->template($template) : $this->links->build($build));
    }

    /** @return array<string, mixed> */
    private function line(?int $templateId, string $title, string $company, \DateTimeImmutable $date, ?DossierBuildState $state, ?int $buildId, string $link): array
    {
        return [
            'templateId' => $templateId,
            'title' => $title,
            'company' => $company,
            'dossierDate' => $date->format('Y-m-d'),
            'buildState' => $state?->value,
            'buildId' => $buildId,
            'link' => $link,
        ];
    }
}
