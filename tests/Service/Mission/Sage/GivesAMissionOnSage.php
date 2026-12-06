<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTool;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Avril sur Sage » given to a distribution of the demonstration's template to Léa and Hugo (lot 8):
 * the world the Sage deposits and their correction are tested on.
 */
trait GivesAMissionOnSage
{
    /** @return array{MissionAssignment, User, User, Dossier, Dossier} */
    private function givenOnSage(): array
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $installer = $container->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');

        $teacher = new User('uid:sage-prof', 'prof.sage', 'Prof Sage', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        $lea = new User('uid:sage-lea', 'lea.sage', 'Léa Sage', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
        $hugo = new User('uid:sage-hugo', 'hugo.sage', 'Hugo Sage', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
        $year = new SchoolYear(new \DateTimeImmutable('2038-09-01'), new \DateTimeImmutable('2039-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 Sage', ClassLevel::First, $at);
        foreach ([$teacher, $lea, $hugo, $year, $class] as $entity) {
            $entityManager->persist($entity);
        }
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $copies = [];
        foreach ([$lea, $hugo] as $student) {
            $copy = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, $at, $teacher);
            $entityManager->persist($copy);
            $entityManager->flush();
            $container->get(DossierCopier::class)->copy($template, $copy, CopyKind::Template);
            $line = DistributionCopy::forStudent($distribution, $student);
            $line->markReady($copy, $at);
            $entityManager->persist($line);
            $copies[] = $copy;
        }
        $entityManager->flush();

        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Avril sur Sage', $teacher, $at);
        $sheet->describe($mission, 'Avril sur Sage', 'Les factures d’avril, saisies dans Sage.', [MissionModule::Documents->value, MissionModule::Accounting->value], $teacher, MissionTool::Sage);
        $assignment = $container->get(MissionAssignments::class)->give($mission, $distribution, new \DateTimeImmutable('2026-12-20 18:00'), $teacher, $at);

        return [$assignment, $lea, $hugo, $copies[0], $copies[1]];
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/Sage/'.$name);
    }
}
