<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use App\Entity\Dossier\DossierBuild;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\DossierBuildRepository;
use App\Security\Voter\DossierBuildVoter;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What the construction's writing tools share, and nothing more: the construction asked for, read through
 * DossierBuildVoter (another's is « introuvable »); the document as the text DossierBuilds measures (1 Mo); the « occupé »
 * answer (conception § 17.7.4), a plain result asked before a quota is taken so that it counts for nothing; and the
 * refusals of DossierBuilds turned into the objects the model reads (§ 17.4.3).
 */
final readonly class McpBuildCalls
{
    public function __construct(
        private DossierBuildRepository $builds,
        private DossierBuildChunkRepository $chunks,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    /** @throws McpToolException */
    public function build(McpToolCall $call, string $attribute = DossierBuildVoter::CHANGE): DossierBuild
    {
        $build = $this->builds->find($call->requiredId('buildId'));
        if (!$build instanceof DossierBuild || !$this->authorization->isGranted($attribute, $build)) {
            throw new McpToolException('Construction introuvable : donne le `buildId` d’une de tes constructions (`whoami` ou `template_list` les listent).');
        }

        return $build;
    }

    /**
     * The chunk sent, as JSON text: an object is encoded once (its zeros kept), a text kept as it came - the
     * validator then measures it against the format's 1 Mo.
     *
     * @throws McpToolException
     */
    public static function document(McpToolCall $call): string
    {
        $document = $call->arguments->toArray()['document'] ?? null;
        if (\is_string($document) && '' !== trim($document)) {
            return $document;
        }
        if (\is_array($document) && [] !== $document) {
            return json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
        }

        throw new McpToolException('L’argument « document » est obligatoire : le morceau, un objet JSON au format de `format_guide`.');
    }

    /**
     * The « occupé » answer while a chunk of the construction installs, null otherwise: a plain result, never `isError`
     * (step 10.Q - a waiting state, not a failure), asked before any quota is taken so that it counts for nothing.
     */
    public function busy(DossierBuild $build): ?McpToolResult
    {
        $installing = $this->chunks->findInstalling($build);
        if (null === $installing) {
            return null;
        }

        return self::busyAnswer(\sprintf('Occupé : le morceau n° %d (%s) est en cours d’installation. Réessaie dans %d secondes ; rien n’a été écrit ni compté.', $installing->getRank(), $installing->getKind()->label(), DossierBuilds::BUSY_SECONDS), $installing->getRank(), DossierBuilds::BUSY_SECONDS);
    }

    public static function refused(BuildRefusal $refusal): McpToolException
    {
        return McpToolException::withData($refusal->message, $refusal->toArray());
    }

    /**
     * A gesture DossierBuilds refused before writing: busy, answered as a plain result with its seconds (a chunk began
     * to install between the question and the gesture), or the reason in French, thrown as a refusal.
     *
     * @throws McpToolException when it is not « occupé »
     */
    public function answerRefused(?DossierBuild $build, DossierBuildRefused $refused): McpToolResult
    {
        if (null !== $refused->retryAfterSeconds) {
            return self::busyAnswer($refused->getMessage(), null === $build ? null : $this->chunks->findInstalling($build)?->getRank(), $refused->retryAfterSeconds);
        }

        throw McpToolException::withData($refused->getMessage(), ['refused' => ['code' => 'construction', 'message' => $refused->getMessage()], 'written' => 'rien']);
    }

    private static function busyAnswer(string $message, ?int $installing, int $seconds): McpToolResult
    {
        return McpToolResult::data(['busy' => true, 'installing' => $installing, 'retryAfterSeconds' => $seconds, 'message' => $message, 'written' => 'rien']);
    }

    /** The connection the call came through, written in the trail (« via Claude, connexion n° 12 »). */
    public static function connection(McpToolCall $call): ?int
    {
        return $call->grant?->getId();
    }
}
