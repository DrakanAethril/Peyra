<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Shared\ReleaseTask;
use App\Enum\Dossier\DossierKind;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\CanonicalDossierExport;
use App\Tests\Support\PreparesExam;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The release reset of December 2026 (step 9A.P): on an exam that started, an ordinary distribution of the
 * demonstration with a mission given and played, the dry run says what would go and writes nothing; the run
 * leaves no distribution and no dossier handed out, keeps the accounts, the classes, the other templates and
 * the missions (the one played on the demonstration without its template), and gives back both demonstration
 * templates as a fresh installation makes them; a second run does nothing.
 */
final class ReleaseResetDossiersCommandTest extends WebTestCase
{
    use PreparesExam;

    public function testTheHandedOutDossiersGoAndTheDemonstrationComesBackAsNew(): void
    {
        [$client, $session] = $this->prepareExam();
        [$session] = $this->startExam($client, $session, null);
        $examTemplateId = $session->getMission()->getTemplate()?->getId();
        $classId = $session->getSchoolClass()->getId();
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-11-29 08:00');
        $container->get(RegulatorySync::class)->run($at);
        $demo = $container->get(DemoInstaller::class);
        $demo->installTemplate('test', $at);
        $demo->installYearTemplate('test', $at);
        $quarter = $demo->findTemplate() ?? throw new \LogicException('Installed.');
        $year = $demo->findYearTemplate() ?? throw new \LogicException('Installed.');
        $export = new CanonicalDossierExport($container->get(Connection::class), $container->get(CopyPlan::class), $container->get(DossierCopier::class));
        $before = self::fresh([$export->of($quarter), $export->of($year)]);
        $oldIds = [$quarter->getId(), $year->getId()];

        // The quarter handed out to BTS CG 1, a mission of prof.durand given to it.
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $class = $entityManager->getRepository(SchoolClass::class)->find($classId) ?? throw new \LogicException('Built.');
        $distribution = $container->get(Distributions::class)->launch($container->get(DistributionPlanner::class)->plan($quarter, $class, DistributionChoices::first()), $durand, $at);
        foreach ($container->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            $container->get(DistributionRunner::class)->make($id, $at);
        }
        $mission = $container->get(MissionSheet::class)->create($quarter, 'Avril sur Vasseur', $durand, $at);
        $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+7 days'), $durand, $at);
        $missionId = $mission->getId();
        $entityManager->clear();

        $users = $this->rows($entityManager, User::class);
        $classes = $this->rows($entityManager, SchoolClass::class);
        self::assertSame(2, $this->rows($entityManager, Distribution::class));
        self::assertSame(4, $this->countKind($entityManager, DossierKind::Student));

        $tester = new CommandTester(new Application($client->getKernel())->find('app:release:reset-dossiers'));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/Distributions retirées\s+2\b/', $display);
        self::assertMatchesRegularExpression('/dont épreuves commencées\s+1\b/', $display);
        self::assertMatchesRegularExpression('/Dossiers d’étudiant\s+4\b/', $display);
        self::assertMatchesRegularExpression('/Missions données\s+2\b/', $display);
        self::assertMatchesRegularExpression('/Modèles de démonstration remplacés\s+2\b/', $display);
        self::assertMatchesRegularExpression('/Missions gardées sur ces modèles \(sans modèle ensuite\)\s+1\b/', $display);
        self::assertSame(2, $this->rows($entityManager, Distribution::class), 'Essai à blanc : rien n’est écrit.');
        self::assertNull($entityManager->getRepository(ReleaseTask::class)->findOneBy([]));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        $entityManager->clear();
        foreach ([Distribution::class, DistributionCopy::class, ExamSession::class, ExamCandidate::class, MissionAssignment::class] as $class) {
            self::assertSame(0, $this->rows($entityManager, $class), $class);
        }
        foreach ([DossierKind::Student, DossierKind::Group, DossierKind::SageDeposit] as $kind) {
            self::assertSame(0, $this->countKind($entityManager, $kind), $kind->value);
        }
        self::assertSame($users, $this->rows($entityManager, User::class));
        self::assertSame($classes, $this->rows($entityManager, SchoolClass::class));
        self::assertNotNull($entityManager->find(Dossier::class, $examTemplateId), 'Le modèle de l’épreuve n’est pas celui de la démonstration : il reste.');
        $kept = $entityManager->find(Mission::class, $missionId) ?? throw new \LogicException('No door deletes a mission: it stays.');
        self::assertNull($kept->getTemplate());
        self::assertTrue($entityManager->getRepository(ReleaseTask::class)->findOneBy([])?->isDone());

        $demo = $container->get(DemoInstaller::class);
        $quarter = $demo->findTemplate() ?? throw new \LogicException('Installed again.');
        $year = $demo->findYearTemplate() ?? throw new \LogicException('Installed again.');
        self::assertNotContains($quarter->getId(), $oldIds);
        self::assertNotContains($year->getId(), $oldIds);
        self::assertCount(2, $demo->findInstalled());
        self::assertSame($before, self::fresh([$export->of($quarter), $export->of($year)]), 'Les deux modèles comme une installation neuve.');

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('déjà faite', $tester->getDisplay());
        self::assertSame([$quarter->getId(), $year->getId()], array_map(static fn ($template): ?int => $template->getId(), $demo->findInstalled()));
    }

    /**
     * Two installations of the demonstration differ in three things only, none of them the dossier's content: the
     * real time the e-invoices were deposited on the simulated platform, the random names of the files (pièces,
     * PDFs), and the fingerprint a VAT return keeps of the books it was prepared on, which hashes the entries' ids.
     *
     * @param list<array<string, list<array<string, mixed>>>> $exports
     *
     * @return list<array<string, list<array<string, mixed>>>>
     */
    private static function fresh(array $exports): array
    {
        foreach ($exports as &$export) {
            foreach ($export as &$rows) {
                foreach ($rows as &$row) {
                    if (\array_key_exists('deposited_at', $row) && \array_key_exists('pdf_key', $row) && null !== $row['deposited_at']) {
                        $row['deposited_at'] = 'heure réelle';
                    }
                    if (\array_key_exists('books_basis', $row) && null !== $row['books_basis']) {
                        $row['books_basis'] = 'empreinte';
                    }
                    foreach ($row as $column => $value) {
                        if (\is_string($value) && str_starts_with($value, '…/')) {
                            $row[$column] = preg_replace('/[0-9a-f]{32}(\.\w+)$/', '…$1', $value);
                        }
                    }
                }
            }
        }

        return $exports;
    }

    /** @param class-string $entity */
    private function rows(EntityManagerInterface $entityManager, string $entity): int
    {
        return $entityManager->getRepository($entity)->count([]);
    }

    private function countKind(EntityManagerInterface $entityManager, DossierKind $kind): int
    {
        return $entityManager->getRepository(Dossier::class)->count(['kind' => $kind]);
    }
}
