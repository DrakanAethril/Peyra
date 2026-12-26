<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\RestorePointOrigin;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\DossierBuildRepository;
use App\Repository\Dossier\RestorePointRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildFormat;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Plausibility\DossierPlausibility;
use App\Service\Dossier\Build\Plausibility\PlausibilityFacts;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Dossier\Build\Validation\BuildIndex;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\IntraCommunityVatNumber;
use App\Service\Dossier\Library\TemplateBusy;
use App\Service\Dossier\Library\TemplateDuplicator;
use App\Service\Dossier\Library\TemplateFactory;
use App\Service\Dossier\Library\TemplateStart;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Mission\AnswerKey\BuiltMissions;
use App\Service\Mission\MissionEraser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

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
 * Add (step 10.6b): the next chunk, validated against those installed, refused « occupé » while one installs; a refused
 * chunk is noted on the construction (step 10.13: code, path, chunk, never the document). The queries
 * of a chunk `missions` (step 10.9) are run there on the template's pedagogical base - the validator reads no base -: one
 * SQLite refuses is refused `mission.query`, before anything is kept.
 *
 * Then (step 10.10): « Terminer et contrôler » - the chunks the check needs, the intended faults' missions -, « Relancer
 * le contrôle », the check itself left to app:dossier-build:advance (DossierBuildChecking); « Publier », with the
 * teacher's attestation, on the screen or through the connector, after the same recap (publication()); « Abandonner »,
 * the title typed; « Revenir avant un morceau » (DossierBuildRewind).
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
        private DossierBuildRewind $rewind,
        private RestorePointRepository $restorePoints,
        private RestorePoints $points,
        private DossierEraser $eraser,
        private MissionEraser $missionEraser,
        private ThirdPartyRepository $thirdParties,
        private EmployeeRepository $employees,
        private TemplateDuplicator $duplicator,
        private BuildBaseReader $bases,
        private BuildMissionQueries $queries,
        private BuiltMissions $builtMissions,
        private LockFactory $locks,
        private DossierBuildPrinting $printing,
    ) {
    }

    /**
     * « Prolonger » (`continueFrom`, conception § 17.5.7): a construction made from a copy of a template the teacher may
     * duplicate - the caller asks TemplateVoter::DUPLICATE, as for « Dupliquer » -, Vasseur included. The copy is read
     * once into the construction's base (BuildBase), which stands for its chunks `societe` and `ouverture`; the
     * construction then waits for `scenario` (with the date it moves to), the months after the template's date, then
     * `missions`. Nothing is written when the copy cannot be prolonged.
     *
     * @throws DossierBuildRefused when the teacher already holds three constructions « en construction », or with the
     *                             reason the template cannot be prolonged
     */
    public function continueFrom(User $author, Dossier $source, string $title, ?int $connectionId, \DateTimeImmutable $now): DossierBuild
    {
        if (!$author->isTeacher() || !$source->isTemplate()) {
            throw new \LogicException('A teacher prolongs a template.');
        }
        if (null !== $source->getBuildState()) {
            throw new DossierBuildRefused('Ce modèle est encore en construction : il se prolonge une fois publié.');
        }
        if ($this->builds->countBuilding($author) >= self::BUILDING_LIMIT) {
            throw new DossierBuildRefused(\sprintf('Vous avez déjà %d constructions en cours : terminez-en ou abandonnez-en une avant d’en commencer une autre.', self::BUILDING_LIMIT));
        }
        $title = trim($title);
        if ('' === $title) {
            throw new DossierBuildRefused('Donnez un titre au modèle prolongé : il est un modèle nouveau, la copie de « '.$source->getLibraryTitle().' ».');
        }

        // The template read and judged first: the copy (and its files) is made only for a template that prolongs.
        $references = $this->references->read($source);
        $raw = $this->bases->read($source, $references);
        try {
            $base = BuildBase::fromArray($raw);
        } catch (BuildFault $fault) {
            throw new DossierBuildRefused(\sprintf('Ce modèle ne se prolonge pas : %s (%s)', rtrim($fault->getMessage(), '.'), '' === $fault->path ? 'société' : $fault->path).'.');
        }
        $refusal = $this->validator->prolongation($references->withBase($base));
        if (null !== $refusal) {
            throw new DossierBuildRefused('Ce modèle ne se prolonge pas : '.$refusal->message.' '.$refusal->fix);
        }

        try {
            return $this->entityManager->wrapInTransaction(function () use ($author, $source, $title, $connectionId, $now, $raw, $base): DossierBuild {
                $copy = $this->duplicator->duplicate($source, $author, $now, $title);
                $build = new DossierBuild($author, $copy, BuildFormat::VERSION, $now, $raw);
                $this->entityManager->persist($build);
                $this->entityManager->flush();
                $this->auditTrail->inDossier($copy, AuditAction::BuildProlonged, $author, \sprintf('Construction commencée %s : prolongement de « %s », au %s', self::via($connectionId), $source->getLibraryTitle(), $base->date->format('d/m/Y')), ['build' => $build->getId(), 'source' => $source->getId(), 'connection' => $connectionId]);
                $this->entityManager->flush();

                return $build;
            });
        } catch (TemplateBusy $busy) {
            throw new DossierBuildRefused($busy->getMessage(), TemplateBusy::RETRY_SECONDS);
        }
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
     * counts for nothing, and so is one sent while another is being received (step 15.2: two at once took one rank).
     *
     * @param mixed    $document     the JSON text received, or its decoded data
     * @param int|null $connectionId the connector's connection that sent it
     *
     * @throws DossierBuildRefused when the construction is no longer « en construction », or busy receiving or installing a chunk
     */
    public function add(User $author, DossierBuild $build, mixed $document, ?int $connectionId, \DateTimeImmutable $now): DossierBuildChunk|BuildRefusal
    {
        if ($build->getAuthor() !== $author) {
            throw new \LogicException('A construction is its author’s alone (DossierBuildVoter).');
        }
        // Not the runner's lock, held while a chunk installs or prints: a print never holds the next chunk back.
        $lock = $this->locks->createLock(self::receivingLock((int) $build->getId()), 300.0);
        if (!$lock->acquire()) {
            throw new DossierBuildRefused('Un autre morceau de cette construction est en cours de réception : renvoie celui-ci dans un moment.', self::BUSY_SECONDS);
        }
        try {
            return $this->receive($author, $build, $document, $connectionId, $now);
        } finally {
            $lock->release();
        }
    }

    public static function receivingLock(int $buildId): string
    {
        return 'dossier-build-receiving-'.$buildId;
    }

    private function receive(User $author, DossierBuild $build, mixed $document, ?int $connectionId, \DateTimeImmutable $now): DossierBuildChunk|BuildRefusal
    {
        if (DossierBuildState::Building !== $build->getState()) {
            throw new DossierBuildRefused(\sprintf('La construction est « %s » : elle ne reçoit plus de morceau.', $build->getState()->label()));
        }
        $installing = $this->chunks->findInstalling($build);
        if (null !== $installing) {
            throw new DossierBuildRefused(\sprintf('Le morceau n° %d (%s) est en cours d’installation : renvoie celui-ci dans un moment.', $installing->getRank(), $installing->getKind()->label()), self::BUSY_SECONDS);
        }
        $validation = $this->validator->validate($document, $this->history->references($build));
        if (!$validation->isAccepted()) {
            return $this->noted($build, $validation->refusal ?? throw new \LogicException('A refused chunk says why.'), $connectionId, $now);
        }
        $read = $validation->document ?? throw new \LogicException('An accepted chunk is read.');
        $preview = $validation->preview ?? throw new \LogicException('An accepted chunk is previewed.');
        if ($read->chunk instanceof MissionsChunk) {
            $refused = $this->queries->unrunnable($build->getTemplate(), $read->chunk, BuildRefusal::label($document));
            if (null !== $refused) {
                return $this->noted($build, $refused, $connectionId, $now);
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

    /**
     * A chunk tried and not kept (`dossier_validate`, `dossier_add` in `dryRun`): against the construction's installed
     * chunks, or against nothing for a chunk `societe`; a chunk `missions` has its queries run on the template's base as
     * `add()` does. Its refusal, or what Peyra would compute and the report the construction would have with it. Nothing
     * is written, and a refusal here is not noted.
     *
     * @param mixed $document the JSON text received, or its decoded data
     */
    public function trial(?DossierBuild $build, mixed $document): BuildTrial|BuildRefusal
    {
        $validation = $this->validator->validate($document, null === $build ? $this->references->read() : $this->history->references($build));
        if (!$validation->isAccepted()) {
            return $validation->refusal ?? throw new \LogicException('A refused chunk says why.');
        }
        $read = $validation->document ?? throw new \LogicException('An accepted chunk is read.');
        $preview = $validation->preview ?? throw new \LogicException('An accepted chunk is previewed.');
        if (null !== $build && $read->chunk instanceof MissionsChunk) {
            $refused = $this->queries->unrunnable($build->getTemplate(), $read->chunk, BuildRefusal::label($document));
            if (null !== $refused) {
                return $refused;
            }
        }
        $report = null === $build ? DossierPlausibility::report(PlausibilityFacts::from([[$read, $preview]])) : $this->history->reportWith($build, $read, $preview);

        return new BuildTrial($read, $preview, $report);
    }

    /**
     * « Terminer et contrôler » (conception § 17.5.6): the chunks `societe`, `ouverture`, `scenario` and every month up to
     * the dossier's date installed, and a chunk `missions` when the payroll declared a fault a mission makes find; the
     * construction is then « Contrôle en cours » - its template read only -, the check run by the scheduled command once
     * its pièces are printed.
     *
     * @throws DossierBuildRefused with what is missing
     */
    public function finish(User $author, DossierBuild $build, ?int $connectionId, \DateTimeImmutable $now): void
    {
        $this->expectAuthor($author, $build);
        if (DossierBuildState::Building !== $build->getState()) {
            throw new DossierBuildRefused(\sprintf('La construction est « %s » : elle est déjà terminée%s.', $build->getState()->label(), \in_array($build->getState(), [DossierBuildState::ToCorrect, DossierBuildState::ToReview], true) ? ' ; « Relancer le contrôle » le rejoue' : ''));
        }
        $installing = $this->chunks->findInstalling($build);
        if (null !== $installing) {
            throw new DossierBuildRefused(\sprintf('Le morceau n° %d (%s) est en cours d’installation : termine dans un moment.', $installing->getRank(), $installing->getKind()->label()), self::BUSY_SECONDS);
        }
        $documents = array_map(static fn (array $pair): BuildDocument => $pair[0], $this->history->pairs($build));
        $index = BuildIndex::of($documents, $this->history->references($build));
        $missing = [];
        foreach ([BuildChunkKind::Company, BuildChunkKind::Opening, BuildChunkKind::Scenario] as $kind) {
            if (!$index->has($kind)) {
                $missing[] = 'le morceau `'.$kind->value.'`';
            }
        }
        if ([] === $missing && !$index->monthsDone()) {
            $missing[] = \sprintf('les mois jusqu’à la date du dossier (%s), opérations%s', null === $index->dossierDate ? '' : $index->dossierDate->format('d/m/Y'), $index->hasPayroll ? ' et paie' : '');
        }
        if ([] !== $missing) {
            throw new DossierBuildRefused('La construction n’est pas complète : il manque '.implode(', ', $missing).'.');
        }
        if (!$index->has(BuildChunkKind::Missions)) {
            foreach ($documents as $document) {
                $chunk = $document->chunk;
                if (($chunk instanceof OpeningChunk || $chunk instanceof PayrollChunk) && [] !== $chunk->intendedFaults) {
                    throw new DossierBuildRefused('La paie déclare un écart voulu (`intended_fault`) qu’une mission doit faire trouver, et la construction n’a pas de morceau `missions` : envoie-le, ou reviens au mois de paie pour retirer l’écart.');
                }
            }
        }
        $build->startChecking();
        $this->auditTrail->inDossier($build->getTemplate(), AuditAction::BuildCheckRequested, $author, 'Construction terminée, contrôle automatique demandé '.self::via($connectionId), ['build' => $build->getId(), 'connection' => $connectionId]);
        $this->entityManager->flush();
    }

    /**
     * « Relancer le contrôle » after a correction by hand: a construction « À corriger » or « À relire » is checked again.
     *
     * @throws DossierBuildRefused
     */
    public function recheck(User $author, DossierBuild $build, ?int $connectionId): void
    {
        $this->expectAuthor($author, $build);
        if (!\in_array($build->getState(), [DossierBuildState::ToCorrect, DossierBuildState::ToReview], true)) {
            throw new DossierBuildRefused(\sprintf('La construction est « %s » : le contrôle se relance une fois qu’il a rendu son résultat.', $build->getState()->label()));
        }
        $build->startChecking();
        $this->auditTrail->inDossier($build->getTemplate(), AuditAction::BuildCheckRequested, $author, 'Contrôle automatique relancé '.self::via($connectionId), ['build' => $build->getId(), 'connection' => $connectionId]);
        $this->entityManager->flush();
    }

    /**
     * « Réessayer l'impression » (step 15.2): the pièces Peyra stopped trying to print are tried again in the background.
     *
     * @throws DossierBuildRefused when no printing is stopped, or once the template is published
     */
    public function retryPrint(User $author, DossierBuild $build, \DateTimeImmutable $now): void
    {
        $this->expectAuthor($author, $build);
        $stopped = DossierBuildState::Published === $build->getState() ? [] : array_filter($this->chunks->findInstalled($build), static fn (DossierBuildChunk $chunk): bool => $chunk->isPrintStopped());
        if ([] === $stopped) {
            throw new DossierBuildRefused('Aucune impression n’est arrêtée sur cette construction.');
        }
        foreach ($stopped as $chunk) {
            $chunk->retryPrint($now);
        }
        $this->entityManager->flush();
    }

    /**
     * What « Publier » shows before the teacher attests (the screen, and `dossier_publish` in `dryRun`): the check, the
     * plausibility report, and the names written in the template - the company, its third parties, its employees - to
     * read again for anything real.
     */
    public function publication(DossierBuild $build): BuildPublication
    {
        $template = $build->getTemplate();
        [$parties, $employees] = $this->context->within($template, fn (): array => [
            array_map(static fn ($party): string => $party->getCode().' '.$party->getName(), $this->thirdParties->findByDossier($template)),
            array_map(static fn ($employee): string => $employee->getRegistrationNumber().' '.$employee->getFullName(), $this->employees->findByDossier($template)),
        ]);

        return new BuildPublication(
            (int) $template->getId(),
            $template->getLibraryTitle(),
            $build->getState(),
            $build->getLastCheck(),
            $build->getLastReport(),
            $template->getCompany()->getName(),
            $parties,
            $employees,
            DossierBuildState::ToReview === $build->getState(),
            $this->printing->missing($build),
        );
    }

    /**
     * « Publier » (conception § 17.5.7): a green check and both answers of the teacher's attestation; the template becomes
     * an ordinary one, its step points deleted (the trail says so). The same door for the screen and the connector. The
     * attestation reads « ses corrigés » too: the answer keys its missions recorded wait for no other review (step 10.16b).
     * Pièces not printed ask for a third answer, and are then printed no more (15.R).
     *
     * @throws DossierBuildRefused naming what is missing
     */
    public function publish(User $author, DossierBuild $build, bool $reviewed, bool $noRealData, ?int $connectionId, \DateTimeImmutable $now, bool $withoutPieces = false): void
    {
        $this->expectAuthor($author, $build);
        $missing = [];
        if (DossierBuildState::ToReview !== $build->getState()) {
            $missing[] = \sprintf('un contrôle vert (la construction est « %s »)', $build->getState()->label());
        }
        if (!$reviewed) {
            $missing[] = 'l’attestation « '.BuildPublication::REVIEWED.' »';
        }
        if (!$noRealData) {
            $missing[] = 'l’attestation « '.BuildPublication::NO_REAL_DATA.' »';
        }
        $unprinted = $this->printing->missing($build);
        if ([] !== $unprinted && !$withoutPieces) {
            $missing[] = 'l’attestation « '.BuildPublication::without($unprinted).' », ou leur impression';
        }
        if ([] !== $missing) {
            throw new DossierBuildRefused('La publication demande '.implode(', ', $missing).'.');
        }
        $template = $build->getTemplate();
        $points = $this->restorePoints->findBy(['dossier' => $template, 'origin' => RestorePointOrigin::BuildStep]);
        foreach ($this->chunks->findByBuild($build) as $chunk) {
            $chunk->forgetStepPoint();
            $chunk->stopPrint();
        }
        $build->publish();
        foreach ($this->chunks->findByBuild($build) as $chunk) {
            $this->builtMissions->reviewPublished($chunk->getMissions(), $author, $now);
        }
        $this->auditTrail->inDossier($template, AuditAction::BuildPublished, $author, \sprintf(
            'Construction publiée %s, attestation de l’enseignant : « %s », « %s »%s ; %d %s supprimés',
            self::via($connectionId),
            BuildPublication::REVIEWED,
            BuildPublication::NO_REAL_DATA,
            [] === $unprinted ? '' : ', « '.BuildPublication::without($unprinted).' »',
            \count($points),
            \count($points) > 1 ? 'points d’étape' : 'point d’étape',
        ), ['build' => $build->getId(), 'connection' => $connectionId, 'points' => \count($points)]);
        $this->entityManager->flush();
        foreach ($points as $point) {
            $this->points->delete($point, $author);
        }
    }

    /**
     * « Abandonner » (conception § 17.5.7): the title typed, the template and its construction deleted
     * (DossierEraser), the missions it created with their answer key's copies. Null once done, else the sentence that
     * refuses.
     */
    public function abandon(User $author, DossierBuild $build, string $typedTitle): ?string
    {
        $this->expectAuthor($author, $build);
        $template = $build->getTemplate();
        if (DossierBuildState::Published === $build->getState()) {
            return 'La construction est publiée : son modèle se supprime depuis la bibliothèque, comme tout modèle.';
        }
        if (trim($typedTitle) !== $template->getLibraryTitle()) {
            return \sprintf('Tapez « %s » exactement pour abandonner cette construction.', $template->getLibraryTitle());
        }
        // Under the construction's lock, like the return: a pass, a print or a check running now is never erased under it.
        $lock = $this->locks->createLock(DossierBuildRunner::lockName((int) $build->getId()), 900.0);
        if (!$lock->acquire()) {
            return 'La construction est occupée (un morceau s’installe ou s’imprime, ou le contrôle tourne) : abandonnez dans un moment.';
        }
        try {
            $this->entityManager->refresh($build);
            if (DossierBuildState::Published === $build->getState()) {
                return 'La construction est publiée : son modèle se supprime depuis la bibliothèque, comme tout modèle.';
            }
            if (null !== $this->chunks->findInstalling($build)) {
                return 'Un morceau est en cours d’installation : abandonnez dans un moment.';
            }
            $templateId = (int) $template->getId();
            $buildId = (int) $build->getId();
            $title = $template->getLibraryTitle();
            $missions = [];
            foreach ($this->chunks->findByBuild($build) as $chunk) {
                $missions = [...$missions, ...array_values($chunk->getMissions())];
            }
            foreach ($missions as $missionId) {
                $mission = $this->entityManager->find(Mission::class, $missionId);
                if (null !== $mission) {
                    $this->missionEraser->delete($mission); // clears the unit of work
                }
            }
            // The line outlives the dossier it speaks of: it is kept on the construction, never in the dossier's trail.
            $author = $this->entityManager->find(User::class, $author->getId()) ?? throw new \LogicException('The author outlives the abandon.');
            $this->auditTrail->record(AuditAction::BuildAbandoned, $author, 'dossier_build', (string) $buildId, \sprintf('Construction « %s » abandonnée : le modèle est supprimé', $title), ['template' => $templateId]);
            $this->entityManager->flush();
            $this->entityManager->clear(); // the chunks hold the step points the eraser removes first
            $template = $this->entityManager->find(Dossier::class, $templateId) ?? throw new \LogicException('The template is there.');
            $this->eraser->deleteDossier($template);

            return null;
        } finally {
            $lock->release();
        }
    }

    /**
     * « Revenir avant un morceau » (conception § 17.5.5).
     *
     * @return int how many chunks went back
     *
     * @throws DossierBuildRefused
     */
    public function rewind(User $author, DossierBuild $build, int $rank, ?int $connectionId, \DateTimeImmutable $now): int
    {
        $this->expectAuthor($author, $build);

        return $this->rewind->before($build, $rank, $author, $connectionId, $now);
    }

    /** A refusal kept on the construction (code, path, chunk - never the document), then answered. */
    private function noted(DossierBuild $build, BuildRefusal $refusal, ?int $connectionId, \DateTimeImmutable $now): BuildRefusal
    {
        $build->noteRefusal($refusal->chunk, $refusal->path, $refusal->code->value, $connectionId, $now);
        $this->entityManager->flush();

        return $refusal;
    }

    private function expectAuthor(User $author, DossierBuild $build): void
    {
        if ($build->getAuthor() !== $author) {
            throw new \LogicException('A construction is its author’s alone (DossierBuildVoter).');
        }
    }

    private static function via(?int $connectionId): string
    {
        return null === $connectionId ? 'à l’écran' : 'via Claude, connexion n° '.$connectionId;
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
