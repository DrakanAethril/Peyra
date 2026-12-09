<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Enum\Connector\ConnectorQuota;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierProfile;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Dossier\DossierRepository;
use App\Security\Voter\TemplateVoter;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionLine;
use App\Service\Dossier\Distribution\DistributionPlan;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRefused;
use App\Service\Dossier\Distribution\Distributions;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `distribution_create` (conception § 17.13.2, step 10.16a): a published template handed out to a class of the current
 * year, as « Distribuer » does - the same plan (DistributionPlan::of(), through DistributionPlanner), the same door
 * (Distributions::launch()). With `dryRun`, the récapitulatif and nothing written; without it, the distribution launched,
 * its copies made in the background. `requestId` is its launch key: the same call sent again answers the distribution
 * it made. Students are named by their `studentId` only (`class_get` gives the names). Counted in the class quota.
 */
final readonly class DistributionCreateTool implements McpTool
{
    public function __construct(
        private DossierRepository $dossiers,
        private DistributionRepository $made,
        private DistributionPlanner $planner,
        private Distributions $distributions,
        private AuthorizationCheckerInterface $authorization,
        private McpQuotas $quotas,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'distribution_create';
    }

    public function title(): string
    {
        return 'Distribuer un modèle à une classe';
    }

    public function description(): string
    {
        return 'Distribue un modèle publié (`templateId`, `template_list`) à une classe de l’année courante (`classId`, `class_list`) : un dossier par étudiant (`mode: "individual"`), ou un dossier partagé par groupe (`mode: "groups"`, `groups` dans l’ordre : « Groupe 1 », « Groupe 2 »…, chacun d’au moins deux membres, chaque membre avec un profil facultatif). `pick` coche des étudiants (`studentId` de `class_get`) ; par défaut, tous ceux qui n’ont pas encore de dossier de ce modèle. `start` : la date de départ des dossiers (« AAAA-MM-JJ », celle du modèle par défaut). Appelle d’abord `dryRun: true` : montre le récapitulatif (`sentence`) à l’enseignant et attends son accord explicite. Puis rappelle sans `dryRun` avec un `requestId` de ton choix : rejouer le même appel rend la même distribution. Les copies se font en arrière-plan : leur état se lit par `class_list`. Compté dans le quota des écritures sur les classes.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['templateId', 'classId'],
            'properties' => [
                'templateId' => ['type' => 'integer', 'description' => 'Le modèle publié, lu par `template_list`.'],
                'classId' => ['type' => 'integer', 'description' => 'La classe, lue par `class_list`.'],
                'mode' => ['type' => 'string', 'enum' => ['individual', 'groups'], 'description' => 'Un dossier par étudiant (par défaut) ou un par groupe.'],
                'pick' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Mode individuel : les `studentId` cochés.'],
                'groups' => [
                    'type' => 'array',
                    'description' => 'Mode groupes : les groupes dans l’ordre, chacun ses membres.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'members' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'studentId' => ['type' => 'integer'],
                                    'profile' => ['type' => 'string', 'enum' => array_map(static fn (DossierProfile $profile): string => $profile->value, DossierProfile::cases())],
                                ],
                                'required' => ['studentId'],
                            ]],
                        ],
                        'required' => ['members'],
                    ],
                ],
                'start' => ['type' => 'string', 'description' => 'La date de départ des dossiers, « AAAA-MM-JJ ».'],
                'requestId' => ['type' => 'string', 'description' => 'Sans `dryRun` : un identifiant de ton choix (8 à 64 caractères), le même si tu rejoues l’appel.'],
                'dryRun' => ['type' => 'boolean', 'description' => 'Vrai : le récapitulatif seulement, rien n’est distribué.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $template = $this->dossiers->find($call->requiredId('templateId'));
        if (!$template instanceof Dossier || !$template->isTemplate()) {
            throw new McpToolException('Modèle introuvable : donne le `templateId` d’un modèle publié (`template_list`).');
        }
        if (!$this->authorization->isGranted(TemplateVoter::DISTRIBUTE, $template)) {
            throw new McpToolException(null !== $template->getBuildState() ? 'Seul un modèle publié se distribue : ce modèle est encore en construction (`dossier_publish`).' : 'Modèle introuvable : donne le `templateId` d’un modèle publié (`template_list`).');
        }
        $class = $this->planner->classFor($call->user, $call->requiredId('classId')) ?? throw new McpToolException('Classe introuvable : donne le `classId` d’une classe de l’année courante (`class_list`).');
        $plan = $this->planner->plan($template, $class, $this->choices($call));
        $known = array_map(static fn (DistributionLine $line): int => $line->studentId(), $plan->lines);
        foreach ($plan->choices->picked ?? [] as $id) {
            if (!\in_array($id, $known, true)) {
                throw new McpToolException(\sprintf('L’étudiant %d n’est pas dans cette classe : donne des `studentId` lus par `class_get`.', $id));
            }
        }
        if ($call->arguments->bool('dryRun')) {
            return McpToolResult::data($this->recap($plan) + [
                'then' => $plan->isValid() ? 'Montre ce récapitulatif à l’enseignant ; ne distribue (sans `dryRun`, avec un `requestId`) qu’avec son accord explicite.' : 'La distribution ne peut pas se faire ainsi : corrige ce que dit `faults`.',
                'written' => 'rien',
            ]);
        }
        $requestId = $call->requiredString('requestId');
        if (1 !== preg_match('/^[\w.:-]{8,64}$/', $requestId)) {
            throw new McpToolException('`requestId` : de 8 à 64 caractères, lettres, chiffres, « - », « _ », « . » ou « : ».');
        }
        $key = substr(hash('sha256', $call->user->getId().'|'.$requestId), 0, 32);
        $made = $this->made->findOneBy(['launchKey' => $key]);
        if (!$made instanceof Distribution && !$plan->isValid()) {
            throw McpToolException::withData(array_values($plan->faults)[0], $this->recap($plan) + ['written' => 'rien']);
        }
        if (!$made instanceof Distribution) {
            $this->quotas->take($call->user, ConnectorQuota::ClassWrite, $call->now);
        }
        try {
            // The same `requestId` sent again answers the distribution it made (Distributions::launch()).
            $distribution = $made ?? $this->distributions->launch($plan, $call->user, $call->now, $key, 'via Claude'.(null === McpBuildCalls::connection($call) ? '' : ', connexion n° '.McpBuildCalls::connection($call)));
        } catch (DistributionRefused $refused) {
            throw McpToolException::withData($refused->getMessage(), ['refused' => ['code' => 'distribution', 'message' => $refused->getMessage()], 'written' => 'rien']);
        }

        return McpToolResult::data([
            'distributionId' => $distribution->getId(),
            'title' => $distribution->getTitle(),
            'classId' => $class->getId(),
            'link' => $this->links->distribution($distribution),
            'then' => 'Les copies se font en arrière-plan : `class_list` dit combien sont prêtes. Une mission se donne quand toutes le sont (`mission_assign`).',
        ]);
    }

    /** @throws McpToolException */
    private function choices(McpToolCall $call): DistributionChoices
    {
        $mode = $call->arguments->string('mode', 'individual');
        if (!\in_array($mode, ['individual', 'groups'], true)) {
            throw new McpToolException('`mode` vaut « individual » ou « groups ».');
        }
        $start = $call->optionalDate('start')?->format('Y-m-d') ?? '';
        if ('individual' === $mode) {
            return new DistributionChoices($call->arguments->has('pick') ? $call->arguments->ids('pick') : null, DistributionMode::Individual, [], [], $start);
        }
        $picked = [];
        $groups = [];
        $profiles = [];
        foreach ($call->arguments->objects('groups') as $number => $group) {
            foreach ($group->objects('members') as $member) {
                $id = $member->int('studentId') ?? throw new McpToolException(\sprintf('groups[%d] : chaque membre porte son `studentId`.', $number));
                if (isset($groups[$id])) {
                    throw new McpToolException(\sprintf('L’étudiant %d est dans deux groupes.', $id));
                }
                $profile = $member->string('profile');
                $picked[] = $id;
                $groups[$id] = $number + 1;
                $profiles[$id] = '' === $profile ? null : (DossierProfile::tryFrom($profile) ?? throw new McpToolException(\sprintf('Profil « %s » inconnu : %s.', $profile, implode(', ', array_map(static fn (DossierProfile $one): string => $one->value, DossierProfile::cases())))));
            }
        }
        if ([] === $picked) {
            throw new McpToolException('En mode groupes, donne `groups` : chaque groupe et ses membres (`studentId`).');
        }

        return new DistributionChoices($picked, DistributionMode::Group, $groups, $profiles, $start);
    }

    /** @return array<string, mixed> the récapitulatif, students by their id */
    private function recap(DistributionPlan $plan): array
    {
        $left = [];
        foreach ($plan->lines as $line) {
            if (!$line->ticked) {
                $left[] = ['studentId' => $line->studentId(), 'why' => $line->holds ? 'a déjà un dossier de ce modèle' : 'non coché'];
            }
        }
        $groups = [];
        if (DistributionMode::Group === $plan->mode) {
            foreach ($plan->groups() as $group) {
                $groups[] = ['name' => $group['name'], 'members' => array_map(static fn (array $member): array => ['studentId' => $member[0]->getId(), 'profile' => $member[1]?->value], $group['members'])];
            }
        }

        return [
            'templateId' => $plan->template->getId(),
            'template' => $plan->template->getLibraryTitle(),
            'classId' => $plan->schoolClass->getId(),
            'class' => $plan->schoolClass->getName(),
            'mode' => DistributionMode::Group === $plan->mode ? 'groups' : 'individual',
            'dossiers' => $plan->dossierCount(),
            'students' => \count($plan->ticked()),
            'alreadyHolding' => $plan->holdersTicked(),
            'startDate' => $plan->startDate->format('Y-m-d'),
            'groups' => $groups,
            'leftOut' => $left,
            'faults' => $plan->faults,
            'sentence' => $plan->sentence(),
        ];
    }
}
