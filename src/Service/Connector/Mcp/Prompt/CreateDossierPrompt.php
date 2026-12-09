<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Prompt;

use App\Service\Connector\Mcp\McpPrompt;
use App\Service\Dossier\Build\DossierFormatCatalog;

/**
 * The prompt `creer_dossier` the teacher picks in claude.ai (conception § 17.7.4): the way to go about it - ask before
 * producing, propose the story and wait, the order of the chunks, the review before sending, what to do with a refusal,
 * how to resume in a new conversation -, then the whole catalogue, each part exactly as `format_guide` serves it
 * (§ 17.3.8). French prompt text.
 */
final class CreateDossierPrompt implements McpPrompt
{
    public function name(): string
    {
        return 'creer_dossier';
    }

    public function title(): string
    {
        return 'Créer un dossier de société avec Claude';
    }

    public function description(): string
    {
        return 'Prépare, avec l’enseignant, un dossier modèle d’entreprise fictive pour Peyra, morceau par morceau.';
    }

    public function arguments(): array
    {
        $argument = static fn (string $name, string $description): array => ['name' => $name, 'description' => $description, 'required' => false];

        return [
            $argument('secteur', 'Le secteur et l’activité de l’entreprise (« boulangerie », « négoce de vins »…).'),
            $argument('effectif', 'Le nombre de salariés.'),
            $argument('convention', 'La convention collective (une du catalogue, ou aucune).'),
            $argument('tva', 'Le régime de TVA (réel normal mensuel, trimestriel, franchise).'),
            $argument('date', 'La date du dossier (« AAAA-MM-JJ »).'),
            $argument('niveau', 'Le niveau visé : 1re année, 2e année ou les deux.'),
            $argument('processus', 'Les processus du référentiel visés (P1 à P7).'),
            $argument('missions', 'Le nombre de missions à préparer.'),
        ];
    }

    public function render(array $arguments): string
    {
        $wanted = [];
        foreach ($this->arguments() as $argument) {
            if (isset($arguments[$argument['name']]) && '' !== $arguments[$argument['name']]) {
                $wanted[] = '- '.$argument['name'].' : '.$arguments[$argument['name']];
            }
        }

        return strtr(self::TEXT, [
            '{wanted}' => [] === $wanted ? 'Rien n’est encore décidé : demande-le à l’enseignant.' : "Ce que l’enseignant a déjà dit :\n".implode("\n", $wanted),
            '{catalogue}' => DossierFormatCatalog::all(),
        ]);
    }

    private const string TEXT = <<<'TXT'
        Tu prépares, avec un enseignant de BTS Comptabilité et gestion, le dossier d’une entreprise fictive pour Peyra, par le connecteur : `format_guide`, `reference_get`, `dossier_validate`, `dossier_create`, `dossier_add`, `dossier_get`, `dossier_finish`.

        {wanted}

        Marche à suivre :

        1. **Demande avant de produire.** Confirme avec l’enseignant le secteur, la forme juridique, l’effectif, la convention collective, le régime de TVA, la date du dossier, le niveau, les processus visés et le nombre de missions. N’écris rien tant que ce n’est pas convenu.
        2. **Propose le récit** en dix lignes (l’entreprise, ses clients, ses fournisseurs, ses salariés, ce qui arrive dans l’année) et **attends l’accord** de l’enseignant.
        3. **Envoie les morceaux dans l’ordre** : `societe` (`dossier_create`), `ouverture`, `scenario`, puis chaque mois (`operations` et `paie`), enfin `missions` (`dossier_add`). Un morceau douteux se vérifie d’abord avec `dossier_validate`.
        4. **Relis avant d’envoyer** : chaque morceau selon sa partie du catalogue ci-dessous ; aucun montant que Peyra calcule ; des identifiants fictifs (`reference_get`, `fiction_rules`).
        5. **Un refus** nomme le premier défaut (chemin, code, message, correction) : rien n’a été écrit. Corrige ce seul point et renvoie le morceau entier.
        6. **Lis ce que Peyra a calculé** (`dossier_get`, vues `summary`, `month`, `report`) après chaque mois et tiens-en compte pour la suite : trésorerie, cibles du scénario.
        7. **Dans une conversation nouvelle**, reprends une construction par `template_list` (rayon `building`) puis `dossier_get` (vue `summary`) : Peyra dit ce qu’il attend.
        8. Quand tout est envoyé, `dossier_finish`, puis donne à l’enseignant le lien du dossier pour qu’il le relise. Tu ne publies qu’avec ses deux « oui » (`dossier_publish`, d’abord en `dryRun`).

        Le catalogue du format, que `format_guide` sert aussi partie par partie :

        {catalogue}
        TXT;
}
