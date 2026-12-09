<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Dossier\DossierBuild;
use App\Repository\Dossier\DossierBuildRepository;
use App\Security\Voter\DossierBuildVoter;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpBuildViews;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `dossier_get`: what Peyra computed on a construction of the teacher's - the chunks, a month's figures, a balance, the
 * third parties, a piece, the employees, a payslip, the missions, the report, the check, the refusals noted. Read through
 * DossierBuildVoter (the author's alone, administrators included): a construction that is not theirs is « introuvable ».
 */
final readonly class DossierGetTool implements McpTool
{
    public function __construct(
        private DossierBuildRepository $builds,
        private AuthorizationCheckerInterface $authorization,
        private McpBuildViews $views,
    ) {
    }

    public function name(): string
    {
        return 'dossier_get';
    }

    public function title(): string
    {
        return 'Lire une construction';
    }

    public function description(): string
    {
        return 'Lit ce que Peyra a calculé d’une construction de dossier modèle (la tienne, par `buildId`). Vue `summary` (état, morceaux, mois assemblés, ce qui est attendu ensuite, lien) à appeler pendant l’installation et pour reprendre une construction ; `month` (chiffres d’un mois : CA, achats, TVA, paie, trésorerie, résultat provisoire, cibles ; `month` « AAAA-MM »), `balance` (balance à `date`, `account` = racine ou compte), `third_parties` (soldes et échéances ouvertes à `date`), `invoice` (une pièce ou une vente, `number`), `employees`, `payslip` (`number` = matricule, `month`), `missions` (missions du modèle, sans leur corrigé), `report` (rapport de vraisemblance, noms à relire), `check` (contrôle automatique), `refusals` (les refus de `dossier_add` notés sur la construction : quand, quel morceau, chemin et code, du plus récent au plus ancien, et leur compte par code). Aucun nom d’étudiant ni contenu de dossier d’étudiant n’est lu.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['buildId'],
            'properties' => [
                'buildId' => ['type' => 'integer', 'description' => 'La construction (donnée par `dossier_create`, `whoami` ou `template_list`).'],
                'view' => ['type' => 'string', 'enum' => McpBuildViews::VIEWS, 'description' => 'La vue (`summary` par défaut).'],
                'month' => ['type' => 'string', 'description' => '« AAAA-MM » : vues `month` et `payslip`.'],
                'date' => ['type' => 'string', 'description' => '« AAAA-MM-JJ » : vues `balance` et `third_parties` (la date du dossier par défaut).'],
                'account' => ['type' => 'string', 'description' => 'Racine ou compte (« 411 », « 512100 ») : vue `balance`.'],
                'number' => ['type' => 'string', 'description' => 'Numéro de pièce ou de vente (vue `invoice`), matricule (vue `payslip`).'],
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
        $build = $this->builds->find($call->requiredId('buildId'));
        if (!$build instanceof DossierBuild || !$this->authorization->isGranted(DossierBuildVoter::VIEW, $build)) {
            throw new McpToolException('Construction introuvable : donne le `buildId` d’une de tes constructions (`whoami` ou `template_list` les listent).');
        }
        $month = trim($call->arguments->string('month'));

        return McpToolResult::data($this->views->view($build, trim($call->arguments->string('view', 'summary')), [
            'month' => '' === $month ? null : $month,
            'date' => $call->optionalDate('date'),
            'account' => trim($call->arguments->string('account')),
            'number' => trim($call->arguments->string('number')),
            'page' => $call->page(),
        ]));
    }
}
