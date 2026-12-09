<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\DossierBuildState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\DossierBuildRepository;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\IntraCommunityVatNumber;
use App\Service\Dossier\Library\TemplateFactory;
use App\Service\Dossier\Library\TemplateStart;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueryFailed;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The only door of a construction « Avec Claude » (conception § 17.5.1): each gesture validated in the request - pure,
 * fast - then written, the chunk's installation left to the passes that follow the answer (DossierBuildRunner), each
 * gesture in the template's trail (« via Claude, connexion n° … »).
 *
 * Create (step 10.6a): a chunk `societe` accepted, at most three constructions « en construction » for a teacher, opens
 * the template - its company with the intra-Community VAT number Peyra computes from the SIREN, the exercise the
 * dossier's date falls in, the plan of its reference chart (TemplateFactory::open()) -, its construction in the state
 * « En construction » and the chunk n° 1, to install.
 *
 * Add (step 10.6b): the next chunk, validated against those installed, refused « occupé » while one installs. The queries
 * of a chunk `missions` (step 10.9) are run there on the template's pedagogical base - the validator reads no base -: one
 * SQLite refuses is refused `mission.query`, before anything is kept.
 */
final readonly class DossierBuilds
{
    /** Constructions « en construction » a teacher holds at once (conception § 17.7.7). */
    public const int BUILDING_LIMIT = 3;

    /** What « occupé » asks to wait: a chunk installs in the passes that follow the answer, twelve seconds at most. */
    public const int BUSY_SECONDS = 15;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BuildValidator $validator,
        private BuildReferencesReader $references,
        private DossierBuildRepository $builds,
        private TemplateFactory $templates,
        private ReferenceCharts $charts,
        private AuditTrail $auditTrail,
        private DossierBuildQueue $queue,
        private DossierBuildChunkRepository $chunks,
        private DossierBuildHistory $history,
        private DossierContext $context,
        private SqlDatabaseFile $databases,
    ) {
    }

    /**
     * The construction made from its chunk `societe`, or the chunk's refusal (nothing written).
     *
     * @param mixed    $document     the JSON text received, or its decoded data
     * @param int|null $connectionId the connector's connection that sent it
     *
     * @throws DossierBuildRefused when the teacher already holds three constructions « en construction »
     */
    public function create(User $author, mixed $document, ?int $connectionId, \DateTimeImmutable $now): DossierBuild|BuildRefusal
    {
        if (!$author->isTeacher()) {
            throw new \LogicException('A teacher builds a template.');
        }
        $validation = $this->validator->validate($document, $this->references->read());
        if (!$validation->isAccepted()) {
            return $validation->refusal ?? throw new \LogicException('A refused chunk says why.');
        }
        $read = $validation->document ?? throw new \LogicException('An accepted chunk is read.');
        $preview = $validation->preview ?? throw new \LogicException('An accepted chunk is previewed.');
        if (!$read->chunk instanceof CompanyChunk) {
            throw new \LogicException('A construction starts with its chunk « societe » (BuildOrderRules).');
        }
        if ($this->builds->countBuilding($author) >= self::BUILDING_LIMIT) {
            throw new DossierBuildRefused(\sprintf('Vous avez déjà %d constructions en cours : terminez-en ou abandonnez-en une avant d’en commencer une autre.', self::BUILDING_LIMIT));
        }
        $json = self::json($document);
        $chunk = $read->chunk;
        $build = $this->entityManager->wrapInTransaction(function () use ($author, $read, $chunk, $json, $preview, $connectionId, $now): DossierBuild {
            $template = $this->templates->open($this->start($chunk), $chunk->company->library['title'], 'avec Claude', $author, $now);
            $build = new DossierBuild($author, $template, $read->version, $now);
            $this->entityManager->persist($build);
            $this->entityManager->persist(new DossierBuildChunk($build, 1, $read->kind, null, null, $json, $preview->toArray(), $connectionId, $now));
            $this->entityManager->flush();
            $this->received($build, $read, 1, $author, $connectionId);
            $this->entityManager->flush();

            return $build;
        });
        $this->queue->add($build);

        return $build;
    }

    /**
     * The next chunk of a construction « en construction », or its refusal (nothing written): validated against the
     * chunks installed - the history replayed (DossierBuildHistory) -, then kept with its rank, its period and its preview,
     * to install. One chunk installs at a time: one sent while the previous one installs is answered « occupé » and
     * counts for nothing.
     *
     * @param mixed    $document     the JSON text received, or its decoded data
     * @param int|null $connectionId the connector's connection that sent it
     *
     * @throws DossierBuildRefused when the construction is no longer « en construction », or busy installing a chunk
     */
    public function add(User $author, DossierBuild $build, mixed $document, ?int $connectionId, \DateTimeImmutable $now): DossierBuildChunk|BuildRefusal
    {
        if ($build->getAuthor() !== $author) {
            throw new \LogicException('A construction is its author’s alone (DossierBuildVoter).');
        }
        if (DossierBuildState::Building !== $build->getState()) {
            throw new DossierBuildRefused(\sprintf('La construction est « %s » : elle ne reçoit plus de morceau.', $build->getState()->label()));
        }
        $installing = $this->chunks->findInstalling($build);
        if (null !== $installing) {
            throw new DossierBuildRefused(\sprintf('Le morceau n° %d (%s) est en cours d’installation : renvoie celui-ci dans un moment.', $installing->getRank(), $installing->getKind()->label()), self::BUSY_SECONDS);
        }
        $validation = $this->validator->validate($document, $this->history->references($build));
        if (!$validation->isAccepted()) {
            return $validation->refusal ?? throw new \LogicException('A refused chunk says why.');
        }
        $read = $validation->document ?? throw new \LogicException('An accepted chunk is read.');
        $preview = $validation->preview ?? throw new \LogicException('An accepted chunk is previewed.');
        if ($read->chunk instanceof MissionsChunk) {
            $refused = $this->unrunnable($build, $read->chunk, BuildRefusal::label($document));
            if (null !== $refused) {
                return $refused;
            }
        }
        $json = self::json($document);
        [$from, $to] = match (true) {
            $read->chunk instanceof OperationsChunk, $read->chunk instanceof PayrollChunk => [$read->chunk->from, $read->chunk->to],
            default => [null, null],
        };
        $chunk = $this->entityManager->wrapInTransaction(function () use ($build, $read, $from, $to, $json, $preview, $author, $connectionId, $now): DossierBuildChunk {
            $rank = $this->chunks->countReceived($build) + 1;
            $chunk = new DossierBuildChunk($build, $rank, $read->kind, $from, $to, $json, $preview->toArray(), $connectionId, $now);
            $this->entityManager->persist($chunk);
            $this->entityManager->flush();
            $this->received($build, $read, $rank, $author, $connectionId);
            $this->entityManager->flush();

            return $chunk;
        });
        $this->queue->add($build);

        return $chunk;
    }

    /** The first query of the missions' answer keys the template's pedagogical base does not run, refused; else null. */
    private function unrunnable(DossierBuild $build, MissionsChunk $chunk, string $label): ?BuildRefusal
    {
        $queries = [];
        foreach ($chunk->missions as $i => $mission) {
            foreach (['setup' => $mission->setup, 'answer' => $mission->answer] as $part => $gestures) {
                foreach ($gestures as $j => $gesture) {
                    if (BuildGestureKind::Queries === $gesture->kind) {
                        foreach ($gesture->data->table('queries') as $task => $sql) {
                            $queries[\sprintf('missions[%d].%s[%d].queries.%s', $i, $part, $j, $task)] = \is_string($sql) ? $sql : '';
                        }
                    }
                }
            }
        }
        if ([] === $queries) {
            return null;
        }
        $template = $build->getTemplate();
        $path = $this->context->within($template, fn (): string => $this->databases->write($template));
        try {
            foreach ($queries as $at => $sql) {
                try {
                    SqlDatabaseFile::run($path, $sql);
                } catch (SqlQueryFailed $failed) {
                    return new BuildRefusal($label, $at, BuildRefusalCode::MissionQuery, 'La requête ne s’exécute pas sur la base pédagogique du modèle : '.$failed->getMessage(), 'Écris la requête sur les tables de la base pédagogique (compte, journal, tiers, ecriture, ligne_ecriture, facture…), essaie-la dans l’outil SQL du modèle, puis renvoie le morceau entier.');
                }
            }
        } finally {
            @unlink($path);
        }

        return null;
    }

    /** « Morceau n° 1 (Société) reçu via Claude, connexion n° 12 ». */
    private function received(DossierBuild $build, BuildDocument $read, int $rank, User $author, ?int $connectionId): void
    {
        $this->auditTrail->inDossier($build->getTemplate(), AuditAction::BuildChunkReceived, $author, \sprintf(
            'Morceau n° %d (%s) reçu %s',
            $rank,
            $read->kind->label(),
            null === $connectionId ? 'via Claude' : 'via Claude, connexion n° '.$connectionId,
        ), ['build' => $build->getId(), 'rank' => $rank, 'kind' => $read->kind->value, 'connection' => $connectionId]);
    }

    /** The template's start: the company and its VAT number, the exercise the dossier's date falls in, its reference chart. */
    private function start(CompanyChunk $chunk): TemplateStart
    {
        $file = $chunk->company;
        $current = array_find($file->exercises, static fn (array $exercise): bool => $exercise['start'] <= $file->dossierDate && $file->dossierDate <= $exercise['end'])
            ?? throw new \LogicException('The dossier’s date falls in one of its exercises (BuildReferenceRules).');
        $company = $file->company->withVatNumber(IntraCommunityVatNumber::fromSiren($file->company->getSiren()));

        return new TemplateStart($company, $current['start'], $current['end'], $file->dossierDate, $this->charts->forExerciseStartingOn($current['start']));
    }

    private static function json(mixed $document): string
    {
        return \is_string($document) ? $document : json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }
}
