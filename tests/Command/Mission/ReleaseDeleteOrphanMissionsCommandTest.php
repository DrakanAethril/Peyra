<?php

declare(strict_types=1);

namespace App\Tests\Command\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Shared\ReleaseTask;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Service\Dossier\Library\TemplateDeletion;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Release\OrphanMissionDeletion;
use App\Tests\Support\BuildsLedger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The release task of step 10.P: a template deleted under three missions - one with its answer key played,
 * one without, one still given to a distribution -, a mission on a dossier that is no longer a template, and a
 * mission on a template that exists, with its answer key. The dry run names the orphans and writes nothing; the
 * run deletes the two orphans of the deleted template that are no longer given and the one whose dossier is no
 * longer a template, with their answer keys' copies, and keeps the given one, the other mission, its answer key,
 * every template and dossier, the distribution; a second run does nothing.
 */
final class ReleaseDeleteOrphanMissionsCommandTest extends KernelTestCase
{
    use BuildsLedger;

    public function testTheOrphansGoWithTheirAnswerKeysAndNothingElseIsTouched(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-08 10:00');
        $teacher = new User('uid:orphan-prof', 'prof.orphan', 'Prof Orphelin', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        $student = new User('uid:orphan-lea', 'lea.orphan', 'Léa Orpheline', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
        $year = new SchoolYear(new \DateTimeImmutable('2041-09-01'), new \DateTimeImmutable('2042-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 Orphelins', ClassLevel::First, $at);
        foreach ([$teacher, $student, $year, $class] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $gone = $this->ledgerDossier();
        $kept = $this->ledgerDossier();
        $turned = $this->savedDossier(DossierKind::Template, null);
        $sheet = $container->get(MissionSheet::class);
        $keys = $container->get(AnswerKeys::class);
        $played = $sheet->create($gone, 'Avril, joué', $teacher, $at);
        $playedCopy = $keys->play($played, $teacher, $at);
        $bare = $sheet->create($gone, 'Avril, sans corrigé', $teacher, $at);
        $given = $sheet->create($gone, 'Avril, donné', $teacher, $at);
        $distribution = new Distribution($gone, $teacher, $class, DistributionMode::Individual, $gone->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $entityManager->flush();
        $container->get(MissionAssignments::class)->give($given, $distribution, $at->modify('+7 days'), $teacher, $at);
        $onTurned = $sheet->create($turned, 'Mars, devenu étudiant', $teacher, $at);
        $other = $sheet->create($kept, 'Avril, modèle gardé', $teacher, $at);
        $otherCopy = $keys->play($other, $teacher, $at);
        $ids = [
            'played' => $played->getId(), 'bare' => $bare->getId(), 'given' => $given->getId(), 'onTurned' => $onTurned->getId(), 'other' => $other->getId(),
            'playedCopy' => $playedCopy->getId(), 'otherCopy' => $otherCopy->getId(), 'kept' => $kept->getId(), 'turned' => $turned->getId(), 'distribution' => $distribution->getId(),
        ];
        $container->get(TemplateDeletion::class)->delete($gone, $gone->getLibraryTitle(), 'test');
        // Nothing turns a template into another kind of dossier: the clause is held all the same.
        $container->get(Connection::class)->executeStatement('UPDATE dossier SET kind = :kind WHERE id = :id', ['kind' => DossierKind::Student->value, 'id' => $ids['turned']]);
        $entityManager->clear();
        $missions = $this->rows($entityManager, Mission::class);
        $dossiers = $this->rows($entityManager, Dossier::class);

        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException('Booted.'))->find('app:release:delete-orphan-missions'));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression(\sprintf('/%d\s+Avril, joué\s+Prof Orphelin\s+supprimé\s+dossier n° %d, non enregistré\s+supprimée/', $ids['played'], $ids['playedCopy']), $display);
        self::assertMatchesRegularExpression(\sprintf('/%d\s+Avril, sans corrigé\s+.*\s+aucun\s+supprimée/', $ids['bare']), $display);
        self::assertMatchesRegularExpression(\sprintf('/%d\s+Avril, donné\s+.*\s+gardée : encore donnée à 1 distribution/', $ids['given']), $display);
        self::assertMatchesRegularExpression(\sprintf('/%d\s+Mars, devenu étudiant\s+Prof Orphelin\s+n° %d devenu « Dossier d’étudiant »\s+aucun\s+supprimée/', $ids['onTurned'], $ids['turned']), $display);
        self::assertStringNotContainsString('modèle gardé', $display);
        self::assertSame($missions, $this->rows($entityManager, Mission::class), 'Essai à blanc : rien n’est écrit.');
        self::assertNull($entityManager->getRepository(ReleaseTask::class)->findOneBy(['name' => OrphanMissionDeletion::TASK]));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertStringContainsString('3 missions orphelines supprimées avec leurs corrigés, 1 gardée.', $tester->getDisplay());
        $entityManager->clear();
        foreach (['played', 'bare', 'onTurned'] as $deleted) {
            self::assertNull($entityManager->find(Mission::class, $ids[$deleted]), $deleted);
        }
        self::assertNull($entityManager->find(Dossier::class, $ids['playedCopy']), 'Le dossier du corrigé part avec sa mission.');
        self::assertSame($missions - 3, $this->rows($entityManager, Mission::class));
        self::assertSame($dossiers - 1, $this->rows($entityManager, Dossier::class), 'Aucun autre dossier n’est touché.');
        foreach (['kept', 'turned', 'otherCopy'] as $dossier) {
            self::assertNotNull($entityManager->find(Dossier::class, $ids[$dossier]), $dossier);
        }
        $givenMission = $entityManager->find(Mission::class, $ids['given']) ?? throw new \LogicException('Kept: it is still given.');
        self::assertSame(1, $this->rows($entityManager, MissionAssignment::class, $givenMission));
        self::assertNotNull($entityManager->find(Distribution::class, $ids['distribution']));
        $otherMission = $entityManager->find(Mission::class, $ids['other']) ?? throw new \LogicException('Its template exists.');
        self::assertSame($ids['kept'], $otherMission->getTemplate()?->getId());
        self::assertSame($ids['otherCopy'], $entityManager->getRepository(MissionAnswerKey::class)->findOneBy(['mission' => $otherMission])?->getDossier()?->getId());
        self::assertSame(1, $this->rows($entityManager, MissionAnswerKey::class), 'Les corrigés des missions supprimées partent, l’autre reste.');
        $task = $entityManager->getRepository(ReleaseTask::class)->findOneBy(['name' => OrphanMissionDeletion::TASK]);
        self::assertTrue($task?->isDone());
        self::assertStringContainsString('« Avril, donné » (Prof Orphelin), modèle supprimé, corrigé aucun : gardée', (string) $task->getReport());

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('déjà faite', $tester->getDisplay());
        self::assertSame($missions - 3, $this->rows($entityManager, Mission::class));
    }

    public function testTheEraserRefusesAMissionStillGiven(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-08 10:00');
        $teacher = new User('uid:orphan-prof2', 'prof.orphan2', 'Prof Orphelin', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        $year = new SchoolYear(new \DateTimeImmutable('2043-09-01'), new \DateTimeImmutable('2044-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 Donnée', ClassLevel::First, $at);
        foreach ([$teacher, $year, $class] as $entity) {
            $entityManager->persist($entity);
        }
        $template = $this->savedDossier(DossierKind::Template, null);
        $mission = $container->get(MissionSheet::class)->create($template, 'Donnée', $teacher, $at);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $entityManager->flush();
        $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+7 days'), $teacher, $at);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('encore donnée à 1 distribution');
        $container->get(MissionEraser::class)->delete($mission);
    }

    /** @param class-string $entity */
    private function rows(EntityManagerInterface $entityManager, string $entity, ?Mission $mission = null): int
    {
        $query = null === $mission
            ? $entityManager->createQuery('SELECT COUNT(r) FROM '.$entity.' r')
            : $entityManager->createQuery('SELECT COUNT(r) FROM '.$entity.' r WHERE r.mission = :mission')->setParameter('mission', $mission);
        $value = $query->getSingleScalarResult();

        return \is_int($value) ? $value : (int) (\is_string($value) ? $value : 0);
    }
}
