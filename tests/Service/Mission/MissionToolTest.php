<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTool;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\MissionRules;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * « Mission réalisée sur Sage » (lot 8, step 8.3): ticked on the Général tab, it holds tasks the
 * student declares only - a task the dossier ticks refuses the box, and the box refuses such a task
 * -, it is copied with the mission, and it no longer changes once the mission is given.
 */
final class MissionToolTest extends KernelTestCase
{
    use SavesDossiers;

    public function testAMissionOnSageHoldsDeclaredTasksAndKeepsItsToolOnceGiven(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-06 10:00');
        $teacher = new User('uid:prof.outil', 'prof.outil', 'Prof Outil', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        $entityManager->persist($teacher);
        $template = $this->savedDossier(DossierKind::Template, $teacher);
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Avril', $teacher, $at);
        self::assertSame(MissionTool::Peyra, $mission->getTool());

        $sheet->setTasks($mission, [['title' => 'Saisir les factures', 'instruction' => ''], ['title' => 'Valider', 'instruction' => '', 'check' => 'drafts']], $teacher);
        try {
            $sheet->describe($mission, 'Avril', '', ['documents', 'accounting'], $teacher, MissionTool::Sage);
            self::fail('A task the dossier ticks refuses the box.');
        } catch (MissionRefused $refused) {
            self::assertSame(['tool'], array_keys($refused->errors));
        }
        self::assertSame(MissionTool::Peyra, $mission->getTool());

        $sheet->setTasks($mission, [['title' => 'Saisir les factures', 'instruction' => '']], $teacher);
        $sheet->describe($mission, 'Avril', '', ['documents', 'accounting'], $teacher, MissionTool::Sage);
        self::assertTrue($mission->isOnSage());
        try {
            $sheet->setTasks($mission, [['title' => 'Valider', 'instruction' => '', 'check' => 'drafts']], $teacher);
            self::fail('On Sage, a task the dossier ticks is refused.');
        } catch (MissionRefused $refused) {
            self::assertSame(['task.0.check' => MissionRules::SAGE_TASKS], $refused->errors);
        }
        self::assertTrue($sheet->duplicate($mission, $teacher, $at)->isOnSage());

        $year = new SchoolYear(new \DateTimeImmutable('2042-09-01'), new \DateTimeImmutable('2043-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 outil', ClassLevel::First, $at);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $at, $at);
        foreach ([$year, $class, $distribution] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+1 week'), $teacher, $at);
        try {
            $sheet->describe($mission, 'Avril', '', ['documents', 'accounting'], $teacher, MissionTool::Peyra);
            self::fail('Given, the mission keeps its tool.');
        } catch (MissionRefused $refused) {
            self::assertSame(['tool' => 'La mission est déjà donnée : elle reste réalisée sur Sage.'], $refused->errors);
        }
        // The rest of the tab still saves, the tool unchanged.
        $sheet->describe($mission, 'Avril, sur Sage', '', ['documents', 'accounting'], $teacher, MissionTool::Sage);
        self::assertSame('Avril, sur Sage', $mission->getTitle());
    }
}
