<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\RestorePoint;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Entity\Mission\MissionAssessment;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Entity\Shared\ReleaseTask;
use App\Enum\Dossier\DossierKind;
use App\Repository\Exam\ExamSessionRepository;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Library\TemplateDeletion;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamSessions;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The release reset of December 2026 (step 9A.P, the user's decision of 2026-12-08): Peyra was still on trial
 * in production, so every dossier handed out goes, with everything done on them, and the demonstration's
 * templates are installed again to carry IDCC 3222 - `app:demo:install` never replaces an installed one.
 *
 * Everything goes through the doors that delete on a person's gesture: each distribution is withdrawn
 * (`Distributions::withdraw()`, an exam's through `ExamSessions::delete()`, the refusals of an exam that
 * started lifted for this run alone) - its dossiers with their restore points and Sage deposits
 * (`DossierEraser::deleteDossier()`), its missions given, their progress, corrections, comments and pièces
 * sent going with it -; a dossier of a student, a group or a Sage deposit no distribution names any more, and a
 * restore point's copy no point names, through `DossierEraser::deleteDossier()`; the demonstration's templates
 * through `TemplateDeletion`, then `DemoInstaller` like `app:demo:install`. Accounts, classes, years, the
 * teachers' templates, their missions and answer keys stay; so does the audit trail, which outlives its
 * dossiers. No door deletes a mission: those played on a demonstration template stay, without their template,
 * as after any template deleted.
 *
 * Run once: a `ReleaseTask` row says it began, then that it was done. A run that failed is taken up again by
 * the next, each part asking afresh what is left; the installation is not one transaction, so a resumed run
 * deletes every demonstration template it finds - a half-installed one included - and installs both again.
 */
final readonly class ReleaseDossierReset
{
    public const string TASK = 'reset-dossiers-2026-12';

    private const string DEMO_ACTOR = 'app:demo:install';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExamSessionRepository $sessions,
        private ExamSessions $examSessions,
        private ExamLocks $examLocks,
        private Distributions $distributions,
        private DossierEraser $eraser,
        private TemplateDeletion $templateDeletion,
        private DemoInstaller $demo,
        private RegulatorySync $regulatory,
    ) {
    }

    public function task(): ?ReleaseTask
    {
        return $this->entityManager->getRepository(ReleaseTask::class)->findOneBy(['name' => self::TASK]);
    }

    /**
     * What the reset would delete and replace, by nature, and what it keeps (`--dry-run`): nothing is written.
     *
     * @return array<string, int> by French label, in the order the reset works
     */
    public function inventory(): array
    {
        $handedOut = [DossierKind::Student, DossierKind::Group, DossierKind::SageDeposit];
        $startedSessions = 'SELECT COUNT(DISTINCT IDENTITY(c.session)) FROM '.ExamCandidate::class.' c WHERE c.startedAt IS NOT NULL';
        $demoTemplates = $this->demoTemplates();
        $demoMissions = [] === $demoTemplates ? 0 : $this->count('SELECT COUNT(m.id) FROM '.Mission::class.' m WHERE m.template IN (:templates)', ['templates' => $demoTemplates]);

        return [
            'Distributions retirées' => $this->count('SELECT COUNT(d.id) FROM '.Distribution::class.' d'),
            'dont épreuves' => $this->count('SELECT COUNT(s.id) FROM '.ExamSession::class.' s'),
            'dont épreuves commencées' => $this->count($startedSessions),
            'Copies de distribution' => $this->count('SELECT COUNT(c.id) FROM '.DistributionCopy::class.' c'),
            'Dossiers d’étudiant' => $this->countKind(DossierKind::Student),
            'Dossiers de groupe' => $this->countKind(DossierKind::Group),
            'Dossiers de dépôt Sage' => $this->countKind(DossierKind::SageDeposit),
            'Points de restauration de ces dossiers' => $this->count('SELECT COUNT(p.id) FROM '.RestorePoint::class.' p JOIN p.dossier d WHERE d.kind IN (:kinds)', ['kinds' => $handedOut]),
            'Points de restauration orphelins' => $this->count('SELECT COUNT(d.id) FROM '.Dossier::class.' d WHERE d.kind = :snapshot AND NOT EXISTS (SELECT p.id FROM '.RestorePoint::class.' p WHERE p.snapshot = d)', ['snapshot' => DossierKind::Snapshot]),
            'Missions données' => $this->count('SELECT COUNT(a.id) FROM '.MissionAssignment::class.' a'),
            'Corrections décidées' => $this->count('SELECT COUNT(a.id) FROM '.MissionAssessment::class.' a'),
            'Dépôts Sage' => $this->count('SELECT COUNT(s.id) FROM '.SageDeposit::class.' s'),
            'Candidats d’épreuve' => $this->count('SELECT COUNT(c.id) FROM '.ExamCandidate::class.' c'),
            'Modèles de démonstration remplacés' => \count($demoTemplates),
            'Missions gardées sur ces modèles (sans modèle ensuite)' => $demoMissions,
            'Corrigés gardés de ces missions' => 0 === $demoMissions ? 0 : $this->count('SELECT COUNT(k.id) FROM '.MissionAnswerKey::class.' k JOIN k.mission m WHERE m.template IN (:templates)', ['templates' => $demoTemplates]),
        ];
    }

    /**
     * Runs the reset, or takes up a run that stopped; null when it was already done. Answers what it found to
     * delete before it began (the report kept on the task).
     *
     * @return array<string, int>|null
     */
    public function run(string $actor, \DateTimeImmutable $now): ?array
    {
        $task = $this->task();
        if ($task?->isDone()) {
            return null;
        }
        if (null === $task) {
            $task = new ReleaseTask(self::TASK, $now);
            $this->entityManager->persist($task);
            $this->entityManager->flush();
        }
        $taskId = $task->getId();
        $inventory = $this->inventory();

        $this->examLocks->liftedForReleaseReset(function () use ($actor): void {
            $this->withdrawDistributions($actor);
            $this->deleteLeftDossiers();
        });
        // The demonstration installs IDCC 3222 on its payroll: the convention must be in the base first.
        $this->entityManager->clear();
        $this->regulatory->run($now);
        foreach ($this->demoTemplates() as $template) {
            $this->entityManager->clear();
            $fresh = $this->entityManager->find(Dossier::class, $template) ?? throw new \LogicException('A template found.');
            $this->templateDeletion->delete($fresh, $fresh->getLibraryTitle(), $actor);
        }
        $this->entityManager->clear();
        // Under app:demo:install's name, which the demonstration's histories carry: as a fresh installation.
        $this->demo->installTemplate(self::DEMO_ACTOR, $now);
        $this->demo->installYearTemplate(self::DEMO_ACTOR, $now);

        $this->entityManager->clear();
        $task = $this->entityManager->find(ReleaseTask::class, $taskId) ?? throw new \LogicException('The task was saved.');
        $task->markDone($now, implode("\n", array_map(static fn (string $label, int $count): string => $label.' : '.$count, array_keys($inventory), $inventory)));
        $this->entityManager->flush();

        return $inventory;
    }

    private function withdrawDistributions(string $actor): void
    {
        foreach ($this->ids('SELECT d.id FROM '.Distribution::class.' d ORDER BY d.id') as $id) {
            $this->entityManager->clear();
            $distribution = $this->entityManager->find(Distribution::class, $id);
            if (null === $distribution) {
                continue;
            }
            $session = $this->sessions->findOneByDistribution($distribution);
            $refusal = null === $session
                ? $this->distributions->withdraw($distribution, $distribution->getTitle(), $actor)
                : $this->examSessions->delete($session, $session->getTitle(), $actor);
            if (null !== $refusal) {
                throw new \RuntimeException(\sprintf('Distribution n° %d : %s', $id, $refusal));
            }
        }
    }

    /** The handed-out dossiers no distribution names any more, then the restore points' copies no point names. */
    private function deleteLeftDossiers(): void
    {
        $left = [
            ...$this->ids('SELECT d.id FROM '.Dossier::class.' d WHERE d.kind IN (:kinds) ORDER BY d.id', ['kinds' => [DossierKind::Student, DossierKind::Group, DossierKind::SageDeposit]]),
            ...$this->ids('SELECT d.id FROM '.Dossier::class.' d WHERE d.kind = :snapshot AND NOT EXISTS (SELECT p.id FROM '.RestorePoint::class.' p WHERE p.snapshot = d) ORDER BY d.id', ['snapshot' => DossierKind::Snapshot]),
        ];
        foreach ($left as $id) {
            $this->entityManager->clear();
            $dossier = $this->entityManager->find(Dossier::class, $id);
            if (null !== $dossier) {
                $this->eraser->deleteDossier($dossier);
            }
        }
    }

    /**
     * The ids of the common library's demonstration templates: the first quarter's, the year's, and one an
     * installation that stopped left half made (`DemoInstaller::findInstalled()`).
     *
     * @return list<int>
     */
    private function demoTemplates(): array
    {
        return array_map(static fn (Dossier $template): int => (int) $template->getId(), $this->demo->findInstalled());
    }

    private function countKind(DossierKind $kind): int
    {
        return $this->count('SELECT COUNT(d.id) FROM '.Dossier::class.' d WHERE d.kind = :kind', ['kind' => $kind]);
    }

    /** @param array<string, mixed> $parameters */
    private function count(string $dql, array $parameters = []): int
    {
        $value = $this->entityManager->createQuery($dql)->setParameters($parameters)->getSingleScalarResult();

        return \is_int($value) ? $value : (int) (\is_string($value) ? $value : 0);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<int>
     */
    private function ids(string $dql, array $parameters = []): array
    {
        $rows = $this->entityManager->createQuery($dql)->setParameters($parameters)->getSingleColumnResult();

        return array_values(array_map(static fn (mixed $id): int => \is_int($id) ? $id : (int) (\is_string($id) ? $id : 0), $rows));
    }
}
