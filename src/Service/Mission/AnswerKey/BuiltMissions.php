<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Audit\AuditAction;
use App\Enum\Mission\BuiltMissionPlay;
use App\Repository\Document\DocumentRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Audit\AuditTrail;
use App\Service\Document\Documents;
use App\Service\Dossier\Build\Construction\BuildBaseReader;
use App\Service\Dossier\Build\Construction\BuildMissionQueries;
use App\Service\Dossier\Build\Construction\DossierBuildAssembly;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\Chunk\BuildMission;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Build\Validation\BuildValidation;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\MissionSheet;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The missions Claude writes outside a construction (conception § 17.13.2, step 10.16b): `mission_create` and
 * `mission_update`. A mission is checked whole against its template as it stands (BuildValidator::mission(), the
 * template read as a prolongation reads it, BuildBaseReader), written at once - its title, its document kept, its play
 * « en attente » - and its answer key played in the background (play(): the request's end, BuiltMissionPlayListener, else
 * app:dossier-build:advance), through MissionBuilder::build(): its pièces generated in the template, its settings, its
 * answer key replayed in a copy from the gestures and recorded « à relire ». A play refused by a door is rolled back
 * whole and noted on the mission (`failed`, its reasons). Replacing a mission - only one written in the format, never
 * given - takes back what its last play left: its generated pièces (Documents::withdrawGenerated()), its answer key and
 * the key's copy; the review goes with it.
 */
final readonly class BuiltMissions
{
    public const string FAILURE = 'Le jeu du corrigé s’est arrêté sur une erreur de Peyra : rien n’en a été gardé. Renvoie la mission (`mission_update`) ou préviens l’administrateur.';

    public function __construct(
        private ManagerRegistry $registry,
        private Connection $connection,
        private LockFactory $locks,
        private BuildValidator $validator,
        private BuildReferencesReader $references,
        private BuildBaseReader $bases,
        private BuildMissionQueries $queries,
        private MissionSheet $sheet,
        private MissionBuilder $builder,
        private AnswerKeys $answerKeys,
        private MissionAnswerKeyRepository $keys,
        private MissionRepository $missions,
        private MissionEraser $missionEraser,
        private DocumentRepository $documents,
        private Documents $documentDoor,
        private DossierEraser $eraser,
        private DossierFiles $files,
        private DossierContext $context,
        private AuditTrail $auditTrail,
        private BuiltMissionQueue $queue,
        private LoggerInterface $logger,
    ) {
    }

    /** The mission checked against its template, nothing written: accepted, or refused at its first fault. */
    public function trial(Dossier $template, mixed $document, ?Mission $replaced = null): BuildValidation
    {
        return $this->check($template, $document, $replaced)[0];
    }

    /**
     * `mission_create`: the mission written on the template, its answer key queued to be played; its refusal otherwise,
     * nothing written.
     *
     * @throws MissionRefused
     */
    public function create(Dossier $template, mixed $document, User $author, string $origin, \DateTimeImmutable $now): Mission|BuildRefusal
    {
        $validation = $this->trial($template, $document);
        if (!$validation->isAccepted()) {
            return $validation->refusal ?? throw new \LogicException('A refused mission says why.');
        }
        $written = self::written($validation);
        $mission = $this->sheet->create($template, $written->sheet->text('title'), $author, $now);
        $mission->awaitPlay($written->sheet->raw());
        $this->auditTrail->inDossier($template, AuditAction::MissionChanged, $author, \sprintf('Mission « %s » écrite %s : son corrigé se joue en arrière-plan, à relire', $mission->getTitle(), $origin), ['mission' => $mission->getId()]);
        $this->manager()->flush();
        $this->queue->add($mission);

        return $mission;
    }

    /** Why the mission cannot be replaced through the connector, or null. */
    public function updateRefusal(Mission $mission): ?string
    {
        $built = $mission->getBuilt();

        return match (true) {
            null === $built || !\array_key_exists('pieces', $built) => 'Cette mission n’a pas été écrite au format par le connecteur : elle se modifie dans Peyra, onglet par onglet.',
            BuiltMissionPlay::Waiting === $mission->getBuiltPlay() => 'Peyra joue encore le corrigé de cette mission : relis `mission_get` dans un moment, puis renvoie-la.',
            null !== $this->missionEraser->refusal($mission) => 'Cette mission a déjà été donnée : elle ne se remplace plus par le connecteur, l’écran garde la main.',
            default => null,
        };
    }

    /**
     * `mission_update`: the mission replaced whole - what its last play left taken back first, its review with it -, its
     * answer key queued to be played again; its refusal otherwise, nothing written.
     *
     * @throws MissionRefused when the mission cannot be replaced (updateRefusal()) or a pièce of it was processed
     */
    public function update(Mission $mission, mixed $document, User $author, string $origin, \DateTimeImmutable $now): ?BuildRefusal
    {
        $refusal = $this->updateRefusal($mission);
        if (null !== $refusal) {
            throw MissionRefused::of(['mission' => $refusal]);
        }
        $template = $mission->getTemplate() ?? throw MissionRefused::of(['mission' => 'Le dossier modèle de cette mission a été supprimé.']);
        $validation = $this->trial($template, $document, $mission);
        if (!$validation->isAccepted()) {
            return $validation->refusal ?? throw new \LogicException('A refused mission says why.');
        }
        $written = self::written($validation);
        $missionId = (int) $mission->getId();
        $this->takeBack($mission, $template, $author, $origin);
        $mission = $this->manager()->find(Mission::class, $missionId) ?? throw new \LogicException('The mission outlives its replacement.');
        $author = $this->manager()->find(User::class, $author->getId()) ?? throw new \LogicException('Its author too.');
        $template = $mission->getTemplate() ?? throw new \LogicException('Its template too.');
        $mission->awaitPlay($written->sheet->raw());
        $this->auditTrail->inDossier($template, AuditAction::MissionChanged, $author, \sprintf('Mission « %s » réécrite %s : son corrigé se rejoue en arrière-plan, à relire', $mission->getTitle(), $origin), ['mission' => $missionId]);
        $this->manager()->flush();
        $this->queue->add($mission);

        return null;
    }

    /**
     * Plays the answer key of a mission waiting for it, under the mission's lock (LOCK_DSN): true when a play ran,
     * recorded or failed.
     */
    public function play(int $missionId, \DateTimeImmutable $now): bool
    {
        $lock = $this->locks->createLock('built-mission-'.$missionId, 600.0);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            $mission = $this->manager()->find(Mission::class, $missionId);
            if (null === $mission || BuiltMissionPlay::Waiting !== $mission->getBuiltPlay()) {
                return false;
            }
            $template = $mission->getTemplate();
            if (null === $template) {
                $this->failed($missionId, ['Le dossier modèle de cette mission a été supprimé.']);

                return true;
            }
            [$validation, $base] = $this->check($template, $mission->getBuilt()['document'] ?? [], $mission);
            if (!$validation->isAccepted()) {
                $refused = $validation->refusal ?? throw new \LogicException('A refused mission says why.');
                $this->failed($missionId, [\sprintf('%s (%s) %s', $refused->message, $refused->path, $refused->fix)]);

                return true;
            }
            $this->build($mission, self::written($validation), self::facts($base), $now);

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The answer keys the missions of a construction recorded, reviewed by its publication: the author's attestation
     * reads « ses corrigés » (DossierBuilds::publish()).
     *
     * @param array<array-key, int> $missionIds
     */
    public function reviewPublished(array $missionIds, User $author, \DateTimeImmutable $now): void
    {
        foreach ($missionIds as $id) {
            $mission = $this->manager()->find(Mission::class, $id);
            if (null !== $mission && true === $this->keys->findOneByMission($mission)?->awaitsReview()) {
                $this->answerKeys->review($mission, $author, $now);
            }
        }
    }

    /**
     * The validation, with the template's base it was read against (null when the template does not read as one).
     *
     * @return array{0: BuildValidation, 1: ?BuildBase}
     */
    private function check(Dossier $template, mixed $document, ?Mission $replaced): array
    {
        $references = $this->references->read($template);
        try {
            $base = BuildBase::fromArray($this->bases->read($template, $references));
        } catch (BuildFault $fault) {
            $refusal = BuildRefusal::of($fault, 'le modèle');

            return [BuildValidation::refused(new BuildRefusal($refusal->chunk, '' === $refusal->path ? 'templateId' : $refusal->path, $refusal->code, 'Ce modèle ne reçoit pas de mission au format : '.$refusal->message, $refusal->fix)), null];
        }
        $taken = [];
        foreach ($this->missions->findByTemplate($template) as $other) {
            $key = $other->getBuilt()['document']['key'] ?? null;
            if ($other !== $replaced && \is_string($key)) {
                $taken[] = $key;
            }
        }
        $validation = $this->validator->mission($document, $references->withBase($base), $taken);
        $chunk = $validation->document?->chunk;
        if ($chunk instanceof MissionsChunk) {
            $refusal = $this->queries->unrunnable($template, $chunk, 'la mission');
            if (null !== $refusal) {
                return [BuildValidation::refused(BuildValidator::single($refusal)), $base];
            }
        }

        return [$validation, $base];
    }

    /** The play itself, in one transaction: rolled back whole on a refusal, the files it wrote deleted, the refusal noted. */
    private function build(Mission $mission, BuildMission $written, MissionMarkerFacts $facts, \DateTimeImmutable $now): void
    {
        $missionId = (int) $mission->getId();
        /** @var list<Document|Dossier> $made */
        $made = [];
        $level = $this->connection->getTransactionNestingLevel();
        $this->connection->beginTransaction();
        try {
            $this->builder->build($mission, $written, $facts, $mission->getAuthor() ?? throw new \LogicException('A mission written through the connector has its author.'), $now, 'mission', static function (Document|Dossier $one) use (&$made): void {
                $made[] = $one;
            });
            $mission->played();
            $this->auditTrail->record(AuditAction::MissionChanged, 'Peyra', 'mission', (string) $missionId, \sprintf('Mission « %s » : corrigé joué à partir des gestes de Claude, à relire', $mission->getTitle()));
            $this->manager()->flush();
            $this->connection->commit();
        } catch (\Throwable $exception) {
            // What the play wrote in the storage, read before the manager forgets it.
            $files = [];
            $copies = [];
            foreach ($made as $one) {
                if ($one instanceof Document) {
                    $files[(int) $one->getDossier()->getId()][] = $one->getFileKey();
                } else {
                    $copies[] = (int) $one->getId();
                }
            }
            $this->recover($level);
            try {
                foreach ($files as $dossierId => $keys) {
                    $this->files->deleteKeys($dossierId, $keys);
                }
                foreach ($copies as $copyId) {
                    $this->eraser->deleteFilesOf($copyId);
                }
            } catch (\Throwable $left) {
                $this->logger->error('Mission {mission}: the files of a failed play were not all deleted: {message}', ['mission' => $missionId, 'message' => $left->getMessage(), 'exception' => $left]);
            }
            $reasons = match (true) {
                $exception instanceof \InvalidArgumentException => [$exception->getMessage()],
                $exception instanceof MissionRefused => [] === $exception->errors ? [$exception->getMessage()] : array_values($exception->errors),
                $exception instanceof ClosingRefused => $exception->reasons,
                default => [self::FAILURE],
            };
            if (!$exception instanceof \InvalidArgumentException && !$exception instanceof MissionRefused && !$exception instanceof ClosingRefused) {
                $this->logger->error('Mission {mission}: its answer key was not played: {message}', ['mission' => $missionId, 'message' => $exception->getMessage(), 'exception' => $exception]);
            }
            $this->failed($missionId, $reasons);
        }
    }

    /** @param list<string> $reasons */
    private function failed(int $missionId, array $reasons): void
    {
        $mission = $this->manager()->find(Mission::class, $missionId) ?? throw new \LogicException('The mission outlives its play.');
        $mission->playFailed($reasons);
        $this->auditTrail->record(AuditAction::MissionChanged, 'Peyra', 'mission', (string) $missionId, \sprintf('Mission « %s » : le jeu du corrigé s’est arrêté sur un refus : %s', $mission->getTitle(), implode(' ', $reasons)));
        $this->manager()->flush();
    }

    /**
     * What the mission's last play left, taken back before it is replaced: the pièces generated in the template (each
     * one still « à traiter », checked before anything is written), then its answer key and the key's copy. Clears the
     * unit of work.
     *
     * @throws MissionRefused
     */
    private function takeBack(Mission $mission, Dossier $template, User $author, string $origin): void
    {
        $ids = $mission->getBuiltPieces();
        $why = \sprintf('la mission « %s » est réécrite %s', $mission->getTitle(), $origin);
        $keys = $this->context->within($template, function () use ($template, $ids, $author, $why): array {
            $pieces = array_values(array_filter(array_map(fn (int $id): ?Document => $this->documents->findOneInDossier($template, $id), $ids)));
            foreach ($pieces as $piece) {
                if (!$piece->getState()->isOpen()) {
                    throw MissionRefused::of(['mission' => \sprintf('La pièce %s de cette mission a été traitée dans le modèle : elle reste, et la mission ne se remplace plus par le connecteur.', $piece->getNumber() ?? $piece->getFileName())]);
                }
            }
            // The second arrivals first: each names its first.
            usort($pieces, static fn (Document $a, Document $b): int => (null === $b->getDuplicateOf()) <=> (null === $a->getDuplicateOf()));
            $keys = array_map(fn (Document $piece): string => $this->documentDoor->withdrawGenerated($piece, $author, $why), $pieces);
            $this->manager()->flush();

            return $keys;
        });
        $this->files->deleteKeys((int) $template->getId(), $keys);

        $answerKey = $this->keys->findOneByMission($mission);
        $copy = $answerKey?->getDossier();
        if (null !== $answerKey) {
            $this->manager()->remove($answerKey);
            $this->manager()->flush();
        }
        if (null !== $copy) {
            $this->eraser->deleteDossier($copy);
        }
        $this->manager()->clear();
    }

    private static function written(BuildValidation $validation): BuildMission
    {
        $chunk = $validation->document?->chunk;

        return $chunk instanceof MissionsChunk && isset($chunk->missions[0]) ? $chunk->missions[0] : throw new \LogicException('An accepted mission is read.');
    }

    /** What the markers read beside the template: the loans of the constructions it comes from. */
    private static function facts(?BuildBase $base): MissionMarkerFacts
    {
        $loans = [];
        foreach ($base->loans ?? [] as $loan) {
            $loans[$loan->text('code')] = ['schedule' => DossierBuildAssembly::schedule($loan), 'first' => $loan->date('first_due_on'), 'released' => $loan->date('released_on')];
        }

        return new MissionMarkerFacts([], [], $loans);
    }

    /** What a failed play left: its transactions rolled back down to where it began, the manager reopened or cleared. */
    private function recover(int $level): void
    {
        while ($this->connection->getTransactionNestingLevel() > $level) {
            $this->connection->rollBack();
        }
        if ($this->manager()->isOpen()) {
            $this->manager()->clear();
        } else {
            $this->registry->resetManager();
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('Doctrine’s manager is an entity manager.');
    }
}
