<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Security\Voter\DossierVoter;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Validation\BuildValidation;
use App\Service\Dossier\Library\TemplateCard;
use App\Service\Dossier\Library\TemplateLibrary;
use App\Service\Mission\MissionRefused;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What `mission_create` and `mission_update` share (conception § 17.13.2, step 10.16b): the template asked for, among
 * those the screen offers to « Nouvelle mission » (TemplateLibrary, DossierVoter::VIEW), never one under construction; the
 * mission as decoded data; the screen's rule on pièces - a mission adds pièces only to a template its author may change
 * (DossierVoter::EDIT), else work on a copy; the summary of an accepted mission; the refusals turned into what the model
 * reads.
 */
final readonly class McpMissionCalls
{
    public function __construct(
        private TemplateLibrary $library,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    /** @throws McpToolException */
    public function template(McpToolCall $call): Dossier
    {
        $id = $call->requiredId('templateId');
        $template = array_find(array_map(static fn (TemplateCard $card): Dossier => $card->template, $this->library->cards($call->user)), fn (Dossier $one): bool => $one->getId() === $id && $this->authorization->isGranted(DossierVoter::VIEW, $one));
        if (null === $template) {
            throw new McpToolException('Modèle introuvable : donne le `templateId` d’un modèle de ta bibliothèque (`template_list`).');
        }
        if (null !== $template->getBuildState()) {
            $message = 'Ce modèle est encore en construction : ses missions s’envoient dans le morceau `missions` (`dossier_add`) ; `mission_create` écrit sur un modèle publié.';

            throw McpToolException::withData($message, ['refused' => ['code' => 'mission.template', 'message' => $message], 'written' => 'rien']);
        }

        return $template;
    }

    /**
     * The mission sent, as data: an object, or its JSON text.
     *
     * @return array<array-key, mixed>
     *
     * @throws McpToolException
     */
    public static function document(McpToolCall $call): array
    {
        $document = $call->arguments->toArray()['document'] ?? null;
        if (\is_string($document) && '' !== trim($document)) {
            try {
                $document = json_decode($document, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new McpToolException('« document » n’est pas du JSON lisible : '.$error->getMessage().'. Renvoie la mission entière, un objet JSON seul.');
            }
        }
        if (!\is_array($document) || [] === $document) {
            throw new McpToolException('L’argument « document » est obligatoire : la mission, un objet JSON de la forme de `format_guide` (partie « Missions »), avec `setup` et `answer`.');
        }

        return $document;
    }

    /**
     * The screen's rule: a mission adds pièces (or, replaced, takes its own back) only on a template its author may change.
     *
     * @param array<array-key, mixed> $document
     *
     * @throws McpToolException
     */
    public function mayWritePieces(Dossier $template, array $document, ?Mission $replaced = null): void
    {
        $pieces = \is_array($document['pieces'] ?? null) && [] !== $document['pieces'];
        if (($pieces || [] !== ($replaced?->getBuiltPieces() ?? [])) && !$this->authorization->isGranted(DossierVoter::EDIT, $template)) {
            $message = 'Vous ne pouvez pas modifier ce modèle : une mission n’y ajoute des pièces que si vous pouvez le modifier. Travaille sur une copie du modèle : l’enseignant le duplique dans sa bibliothèque, puis la mission se crée sur la copie.';

            throw McpToolException::withData($message, ['refused' => ['code' => 'mission.template_edit', 'message' => $message], 'written' => 'rien']);
        }
    }

    /**
     * What an accepted mission will be: its title, its date, its pièces, errors slipped, tasks and gestures.
     *
     * @return array<string, mixed>
     */
    public static function summary(BuildValidation $validation): array
    {
        $chunk = $validation->document?->chunk;
        $mission = $chunk instanceof MissionsChunk ? ($chunk->missions[0] ?? null) : null;
        if (null === $mission) {
            throw new \LogicException('An accepted mission is read.');
        }

        return [
            'key' => $mission->sheet->text('key'),
            'title' => $mission->sheet->text('title'),
            'date' => $mission->sheet->date('date')->format('Y-m-d'),
            'pieces' => \count($mission->pieces),
            'slippedErrors' => array_sum(array_map(\count(...), $mission->errors)),
            'tasks' => \count($mission->sheet->records('tasks')),
            'setupGestures' => \count($mission->setup),
            'answerGestures' => \count($mission->answer),
        ];
    }

    /** @throws McpToolException */
    public static function refusedBy(MissionRefused $refused): McpToolException
    {
        $message = implode(' ', $refused->errors);

        return McpToolException::withData('' === $message ? $refused->getMessage() : $message, ['refused' => ['code' => 'mission', 'errors' => $refused->errors], 'written' => 'rien']);
    }

    /** « via Claude, connexion n° 12 », as the trail writes it. */
    public static function origin(McpToolCall $call): string
    {
        $connection = McpBuildCalls::connection($call);

        return 'via Claude'.(null === $connection ? '' : ', connexion n° '.$connection);
    }
}
