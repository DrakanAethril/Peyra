<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\DossierProfile;
use App\Enum\Identity\ClassLevel;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Identity\EnrolmentRepository;
use App\Repository\Identity\SchoolClassRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Identity\TeacherClassRepository;
use App\Repository\Identity\UserRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Mission\AnswerKey\DemoEInvoicingMissions;
use App\Service\Mission\AnswerKey\DemoExams;
use App\Service\Mission\AnswerKey\DemoMission;
use App\Service\Mission\AnswerKey\DemoPayrollMissions;
use App\Service\Mission\AnswerKey\DemoSageMission;
use App\Service\Mission\AnswerKey\DemoSecondYearMissions;
use App\Service\Mission\AnswerKey\DemoYearMissions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Development only: distributes Menuiserie Vasseur (the common library's template, installed
 * first if missing) to each class of the current year - a dossier to every student who holds none
 * from it yet -, then to the demonstration group as one shared dossier, each member with their
 * profile (Inès Morel « Comptable fournisseurs » of the mock-ups), unless they already share one.
 * Each distribution goes through the distribution's own door, its author the class's first teacher
 * by name (review 2.12a: a distribution without an author had a follow-up nobody could open) - a
 * class without a teacher is left out, said -, and its copies are made here at once. Students are
 * enrolled by their first sign-in: sign them in, then run it. Each distribution made is given the
 * mission of lot 2 (DemoMission): its dossiers move to April, three students of a class play it - a
 * second-year class's, the two missions of lot 5 instead (DemoSecondYearMissions, review 5.8). A
 * first-year class also receives the template a second time, « Vasseur sur Sage », with the same
 * mission played on Sage (DemoSageMission, step 8.9), and once more per payroll mission of lot 9 (M4-A, M4-B,
 * DemoPayrollMissions, step 9A.15: the months before each are played in every dossier). Each case of
 * `fixtures/cases/` that carries payroll missions is treated alike (step 9B.8): its first template, once per
 * mission, to the classes of the year the mission names; its year's and second-year missions (step 9B.9) likewise, each
 * on the template the mission names. Last, a second-year class sits the two mock exams
 * of lot 6 (DemoExams, step 6.5a): an E42 finished, an E5 waiting for its start - their distributions
 * are the exams', never given a mission here.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[AsCommand(name: 'app:dev:dossiers', description: 'Distribue le dossier de démonstration aux étudiants placés cette année')]
final class DevDossiersCommand extends Command
{
    /** The demonstration group: logins and their profiles. */
    public const array GROUP = [
        'ines.morel' => DossierProfile::SupplierAccountant,
        'theo.garnier' => DossierProfile::CustomerAccountant,
        'chloe.fabre' => DossierProfile::ChiefAccountant,
    ];

    public function __construct(
        private readonly DemoInstaller $installer,
        private readonly SchoolYearRepository $years,
        private readonly SchoolClassRepository $classes,
        private readonly EnrolmentRepository $enrolments,
        private readonly DossierRepository $dossiers,
        private readonly UserRepository $users,
        private readonly DistributionPlanner $planner,
        private readonly Distributions $distributions,
        private readonly DistributionCopyRepository $copies,
        private readonly DistributionRunner $runner,
        private readonly TeacherClassRepository $teachers,
        private readonly ClockInterface $clock,
        private readonly DemoMission $mission,
        private readonly DemoSecondYearMissions $secondYear,
        private readonly DistributionRepository $distributionRepository,
        private readonly DemoYearMissions $yearMissions,
        private readonly DemoSageMission $sageMission,
        private readonly DemoExams $exams,
        private readonly ExamSessionRepository $examSessions,
        private readonly DemoEInvoicingMissions $eInvoicingMissions,
        private readonly DemoPayrollMissions $payrollMissions,
        private readonly DossierCases $cases,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $year = $this->years->findCurrent();
        if (null === $year) {
            $io->error('Aucune année courante : lancez d’abord app:dev:school.');

            return Command::FAILURE;
        }
        $this->installer->installTemplate($this->getName() ?? 'app:dev:dossiers', $this->clock->now());
        // The install clears the entity manager: the year is read again.
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $template = $this->installer->findTemplate() ?? throw new \LogicException('The demonstration template is installed.');

        $made = 0;
        foreach ($this->classes->findByYear($year) as $class) {
            $plan = $this->planner->plan($template, $class, DistributionChoices::first());
            if ([] === $plan->ticked()) {
                continue;
            }
            $author = $this->authorOf($class);
            if (null === $author) {
                $io->warning(\sprintf('%s : aucun enseignant dans la classe, rien n’est distribué (lancez app:dev:school).', $class->getName()));
                continue;
            }
            $made += $this->distribute($this->distributions->launch($plan, $author, $this->clock->now()), $io);
        }
        $made += $this->group($template, $year, $io);
        foreach ($this->classes->findByYear($year) as $class) {
            $author = $this->authorOf($class);
            foreach (null === $author ? [] : $this->distributionRepository->findByAuthor($author) as $distribution) {
                if ($distribution->getTemplate() === $template && $distribution->getSchoolClass() === $class && null === $this->examSessions->findOneByDistribution($distribution) && !str_starts_with((string) $distribution->getLaunchKey(), 'demo-payroll-')) {
                    $this->giveMission($distribution, DistributionMode::Individual === $distribution->getMode(), $io);
                }
            }
        }
        $made += $this->distributeSage($io);
        $made += $this->distributePayroll($io);
        $made += $this->distributeYear($io);
        $made += $this->distributeCaseMissions($io);
        $made += $this->distributeEInvoicing($io);
        $this->sitExams($io);
        $io->success(0 === $made ? 'Chaque étudiant placé a déjà son dossier.' : \sprintf('%d %s.', $made, $made > 1 ? 'dossiers créés' : 'dossier créé'));

        return Command::SUCCESS;
    }

    /** The group's shared dossier, for its students enrolled in one class this year who share none yet. */
    private function group(Dossier $template, SchoolYear $year, SymfonyStyle $io): int
    {
        $class = null;
        $picked = [];
        $profiles = [];
        foreach (self::GROUP as $login => $profile) {
            $student = $this->users->findOneBy(['login' => $login]);
            $enrolment = null === $student ? null : $this->enrolments->findOneForStudentAndYear($student, $year);
            if (null === $student || null === $enrolment || ($class instanceof SchoolClass && $enrolment->getSchoolClass() !== $class)) {
                continue;
            }
            if ($this->sharesOne($student, $template)) {
                return 0;
            }
            $class = $enrolment->getSchoolClass();
            $id = $student->getId() ?? 0;
            $picked[] = $id;
            $profiles[$id] = $profile;
        }
        $author = $class instanceof SchoolClass ? $this->authorOf($class) : null;
        if (!$class instanceof SchoolClass || \count($picked) < 2 || null === $author) {
            return 0;
        }
        $choices = new DistributionChoices($picked, DistributionMode::Group, array_fill_keys($picked, 1), $profiles, '');

        return $this->distribute($this->distributions->launch($this->planner->plan($template, $class, $choices), $author, $this->clock->now()), $io);
    }

    /**
     * The mission of lot 2 (`fixtures/demo/mission.yaml`, review 2.12b) given to the distribution
     * unless it already is, its answer key recorded, the dossiers moved to April; three students of
     * an individual distribution play it.
     */
    private function giveMission(Distribution $distribution, bool $played, SymfonyStyle $io): void
    {
        if (ClassLevel::Second === $distribution->getSchoolClass()->getLevel()) {
            if ($this->secondYear->isGiven($distribution)) {
                return;
            }
            foreach ($this->secondYear->give($distribution, $played, $this->clock->now()) as $mission) {
                $io->writeln(\sprintf('  Mission « %s » donnée à %s', $mission->getTitle(), $distribution->getSchoolClass()->getName()));
            }

            return;
        }
        if ($this->mission->isGiven($distribution)) {
            return;
        }
        $mission = $this->mission->give($distribution, $played, $this->clock->now());
        $io->writeln(\sprintf('  Mission « %s » donnée à %s%s', $mission->getTitle(), $distribution->getSchoolClass()->getName(), $played ? ', trois copies avancées dont deux rendues' : ''));
    }

    /**
     * The year's template (« Vasseur, exercice 2026 », review 3.9) distributed to each second-year class, its
     * students holding no copy of it yet, then the two missions of lot 3 given to that distribution
     * (`fixtures/demo/year_missions.yaml`), the first students playing the last one.
     */
    private function distributeYear(SymfonyStyle $io): int
    {
        $this->entityManager->clear();
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $classes = array_values(array_filter($this->classes->findByYear($year), fn (SchoolClass $class): bool => ClassLevel::Second === $class->getLevel() && null !== $this->authorOf($class)));
        if ([] === $classes) {
            return 0;
        }
        $this->installer->installYearTemplate($this->getName() ?? 'app:dev:dossiers', $this->clock->now());
        $template = $this->installer->findYearTemplate() ?? throw new \LogicException('The year template is installed.');
        $made = 0;
        // The install clears the entity manager: the classes are read again.
        $year = $this->years->find($year->getId()) ?? throw new \LogicException('The current year exists.');
        foreach ($this->classes->findByYear($year) as $class) {
            $author = $this->authorOf($class);
            if (ClassLevel::Second !== $class->getLevel() || null === $author) {
                continue;
            }
            $plan = $this->planner->plan($template, $class, DistributionChoices::first());
            if ([] !== $plan->ticked()) {
                $made += $this->distribute($this->distributions->launch($plan, $author, $this->clock->now()), $io);
            }
            foreach ($this->distributionRepository->findByAuthor($author) as $distribution) {
                if ($distribution->getTemplate() === $template && $distribution->getSchoolClass() === $class && null === $this->examSessions->findOneByDistribution($distribution) && !str_starts_with((string) $distribution->getLaunchKey(), 'demo-einvoicing-') && !$this->yearMissions->isGiven($distribution)) {
                    foreach ($this->yearMissions->give($distribution, true, $this->clock->now()) as $mission) {
                        $io->writeln(\sprintf('  Mission « %s » donnée à %s', $mission->getTitle(), $class->getName()));
                    }
                }
            }
        }

        return $made;
    }

    /**
     * The year's and second-year missions of each case of `fixtures/cases/` (step 9B.9): the template the mission names
     * distributed once per mission to each class of the year it names - to every student enrolled, once (the launch key
     * says it was made) -, the mission given to it and its first students' plays made.
     */
    private function distributeCaseMissions(SymfonyStyle $io): int
    {
        $made = 0;
        foreach ($this->cases->slugs() as $slug) {
            $source = $this->cases->find($slug) ?? throw new \LogicException('A case listed is there.');
            $installer = $this->installer->from($source);
            foreach (['year_missions' => $this->yearMissions, 'second_year_missions' => $this->secondYear] as $part => $missions) {
                if (!is_file($source->origin($part))) {
                    continue;
                }
                $missions = $missions->from($source);
                foreach ($missions->file()->missions as $row) {
                    if ('year' === $row['template']) {
                        $installer->installYearTemplate($this->getName() ?? 'app:dev:dossiers', $this->clock->now());
                    } else {
                        $installer->installTemplate($this->getName() ?? 'app:dev:dossiers', $this->clock->now());
                    }
                    $made += $this->distributeMission($installer, $missions, $slug, $part, $row, $io);
                }
            }
        }

        return $made;
    }

    /** @param array{title: string, template: string, classLevel: ClassLevel, ...} $row */
    private function distributeMission(DemoInstaller $installer, DemoYearMissions|DemoSecondYearMissions $missions, string $slug, string $part, array $row, SymfonyStyle $io): int
    {
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $classIds = array_map(static fn (SchoolClass $class): ?int => $class->getId(), array_filter($this->classes->findByYear($year), static fn (SchoolClass $class): bool => $row['classLevel'] === $class->getLevel()));
        $made = 0;
        foreach ($classIds as $classId) {
            // What the mission before loaded is let go (step 9B.P: every flush looks at all of it, and it only grew): the class and the template are read again.
            $this->entityManager->clear();
            $class = $this->classes->find($classId);
            $template = 'year' === $row['template'] ? $installer->findYearTemplate() : $installer->findTemplate();
            $author = null === $class ? null : $this->authorOf($class);
            if (null === $class || null === $template || null === $author) {
                continue;
            }
            // The key is 32 characters at most (Distribution::$launchKey).
            $launchKey = 'demo-mission-'.substr(hash('xxh64', $slug.'/'.$part.'/'.$row['title']), 0, 12).'-'.$classId;
            $distribution = $this->distributionRepository->findOneBy(['launchKey' => $launchKey]);
            if (null === $distribution) {
                $students = array_map(static fn ($enrolment): int => $enrolment->getStudent()->getId() ?? 0, $this->enrolments->findByClass($class));
                if ([] === $students) {
                    continue;
                }
                $plan = $this->planner->plan($template, $class, new DistributionChoices($students, DistributionMode::Individual, [], [], ''));
                $distribution = $this->distributions->launch($plan, $author, $this->clock->now(), $launchKey);
                $made += $this->distribute($distribution, $io);
            }
            // Making the copies may have cleared the entity manager: the distribution is read again.
            $distribution = $this->distributionRepository->find($distribution->getId()) ?? throw new \LogicException('The distribution was just made.');
            if (!$missions->isGiven($distribution)) {
                foreach ($missions->give($distribution, true, $this->clock->now(), $row['title']) as $mission) {
                    $io->writeln(\sprintf('  Mission « %s » donnée à %s', $mission->getTitle(), $distribution->getSchoolClass()->getName()));
                }
            }
        }

        return $made;
    }

    /**
     * « Vasseur sur Sage » (step 8.9): the template distributed a second time to each first-year class,
     * to every student enrolled, once (the distribution's launch key says it was made), then « Avril sur
     * Sage » given to it and its deposits played.
     */
    private function distributeSage(SymfonyStyle $io): int
    {
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $classIds = array_map(static fn (SchoolClass $class): ?int => $class->getId(), array_filter($this->classes->findByYear($year), static fn (SchoolClass $class): bool => ClassLevel::First === $class->getLevel()));
        $made = 0;
        foreach ($classIds as $classId) {
            // What the mission before loaded is let go (step 9B.P: every flush looks at all of it, and it only grew): the class and the template are read again.
            $this->entityManager->clear();
            $class = $this->classes->find($classId);
            $template = $this->installer->findTemplate();
            $author = null === $class ? null : $this->authorOf($class);
            if (null === $class || null === $template || null === $author) {
                continue;
            }
            $key = 'demo-sage-'.$classId;
            $distribution = $this->distributionRepository->findOneBy(['launchKey' => $key]);
            if (null === $distribution) {
                $students = array_map(static fn ($enrolment): int => $enrolment->getStudent()->getId() ?? 0, $this->enrolments->findByClass($class));
                if ([] === $students) {
                    continue;
                }
                $plan = $this->planner->plan($template, $class, new DistributionChoices($students, DistributionMode::Individual, [], [], ''));
                $distribution = $this->distributions->launch($plan, $author, $this->clock->now(), $key);
                $made += $this->distribute($distribution, $io);
            }
            // Making the copies may have cleared the entity manager: the distribution is read again.
            $distribution = $this->distributionRepository->find($distribution->getId()) ?? throw new \LogicException('The distribution was just made.');
            if (!$this->sageMission->isGiven($distribution)) {
                $this->sageMission->give($distribution, $this->clock->now());
                $io->writeln(\sprintf('  Mission « %s » donnée à %s (Vasseur sur Sage)', DemoSageMission::TITLE, $class->getName()));
            }
        }

        return $made;
    }

    /**
     * The payroll missions (`payroll_missions.yaml`) of the demonstration - M4-A and M4-B, step 9A.15 - and of each case
     * that carries some (step 9B.8): the source's first template distributed once per mission to each class of the year
     * the mission names - to every student enrolled, once (the launch key says it was made) - then the mission given to
     * it, the months before it played in each dossier, and its first students' plays made. One distribution each: two
     * missions of one source would play the payroll of the same months.
     */
    private function distributePayroll(SymfonyStyle $io): int
    {
        $made = $this->distributePayrollOf($this->installer, $this->payrollMissions, '', $io);
        foreach ($this->cases->slugs() as $slug) {
            $source = $this->cases->find($slug) ?? throw new \LogicException('A case listed is there.');
            if (!is_file($source->origin('payroll_missions')) || null === $source->part('payroll_missions')) {
                continue;
            }
            $installer = $this->installer->from($source);
            $installer->installTemplate($this->getName() ?? 'app:dev:dossiers', $this->clock->now());
            $made += $this->distributePayrollOf($installer, $this->payrollMissions->from($source), $slug, $io);
        }

        return $made;
    }

    private function distributePayrollOf(DemoInstaller $installer, DemoPayrollMissions $payrollMissions, string $slug, SymfonyStyle $io): int
    {
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $classIds = [];
        foreach ($this->classes->findByYear($year) as $class) {
            $classIds[$class->getLevel()->value][] = $class->getId();
        }
        $made = 0;
        foreach ($payrollMissions->file()->missions as $row) {
            $key = $row['key'];
            foreach ('' === $key ? [] : $classIds[$row['classLevel']->value] ?? [] as $classId) {
                // As above: the class and the template are read again.
                $this->entityManager->clear();
                $class = $this->classes->find($classId);
                $template = $installer->findTemplate();
                $author = null === $class ? null : $this->authorOf($class);
                if (null === $class || null === $template || null === $author) {
                    continue;
                }
                // The key is 32 characters at most (Distribution::$launchKey): a case's is hashed.
                $launchKey = 'demo-payroll-'.('' === $slug ? $key : substr(hash('xxh64', $slug.'/'.$key), 0, 12)).'-'.$classId;
                $distribution = $this->distributionRepository->findOneBy(['launchKey' => $launchKey]);
                if (null === $distribution) {
                    $students = array_map(static fn ($enrolment): int => $enrolment->getStudent()->getId() ?? 0, $this->enrolments->findByClass($class));
                    if ([] === $students) {
                        continue;
                    }
                    $plan = $this->planner->plan($template, $class, new DistributionChoices($students, DistributionMode::Individual, [], [], ''));
                    $distribution = $this->distributions->launch($plan, $author, $this->clock->now(), $launchKey);
                    $made += $this->distribute($distribution, $io);
                }
                // Making the copies may have cleared the entity manager: the distribution is read again.
                $distribution = $this->distributionRepository->find($distribution->getId()) ?? throw new \LogicException('The distribution was just made.');
                if (!$payrollMissions->isGiven($distribution, $key)) {
                    foreach ($payrollMissions->give($distribution, $payrollMissions->file(), true, $this->clock->now(), $key) as $mission) {
                        $io->writeln(\sprintf('  Mission « %s » donnée à %s', $mission->getTitle(), $distribution->getSchoolClass()->getName()));
                    }
                }
            }
        }

        return $made;
    }

    /**
     * The two missions of the electronic invoicing (step 6.3k2, `einvoicing_missions.yaml`) of the demonstration and of
     * each case that carries some (step 9B.9b): the source's year template distributed once per mission to each class of
     * the year the mission names - to every student enrolled, once (the launch key says it was made) -, the mission given
     * to it and its first students' plays made.
     */
    private function distributeEInvoicing(SymfonyStyle $io): int
    {
        $made = $this->distributeEInvoicingOf($this->installer, $this->eInvoicingMissions, '', $io);
        foreach ($this->cases->slugs() as $slug) {
            $source = $this->cases->find($slug) ?? throw new \LogicException('A case listed is there.');
            if (!is_file($source->origin('einvoicing_missions'))) {
                continue;
            }
            $installer = $this->installer->from($source);
            $installer->installYearTemplate($this->getName() ?? 'app:dev:dossiers', $this->clock->now());
            $made += $this->distributeEInvoicingOf($installer, $this->eInvoicingMissions->from($source), $slug, $io);
        }

        return $made;
    }

    private function distributeEInvoicingOf(DemoInstaller $installer, DemoEInvoicingMissions $missions, string $slug, SymfonyStyle $io): int
    {
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $classIds = [];
        foreach ($this->classes->findByYear($year) as $class) {
            $classIds[$class->getLevel()->value][] = $class->getId();
        }
        $made = 0;
        foreach ($missions->file()->missions as $row) {
            $key = $row['key'];
            foreach ($classIds[$row['classLevel']->value] ?? [] as $classId) {
                // As above: the class and the template are read again.
                $this->entityManager->clear();
                $class = $this->classes->find($classId);
                $template = $installer->findYearTemplate();
                $author = null === $class ? null : $this->authorOf($class);
                if (null === $class || null === $template || null === $author) {
                    continue;
                }
                // The key is 32 characters at most (Distribution::$launchKey): a case's is hashed.
                $launchKey = ('' === $slug ? 'demo-einvoicing-'.$key : 'demo-einv-'.substr(hash('xxh64', $slug.'/'.$key), 0, 12)).'-'.$classId;
                $distribution = $this->distributionRepository->findOneBy(['launchKey' => $launchKey]);
                if (null === $distribution) {
                    $students = array_map(static fn ($enrolment): int => $enrolment->getStudent()->getId() ?? 0, $this->enrolments->findByClass($class));
                    if ([] === $students) {
                        continue;
                    }
                    $plan = $this->planner->plan($template, $class, new DistributionChoices($students, DistributionMode::Individual, [], [], ''));
                    $distribution = $this->distributions->launch($plan, $author, $this->clock->now(), $launchKey);
                    $made += $this->distribute($distribution, $io);
                }
                // Making the copies may have cleared the entity manager: the distribution is read again.
                $distribution = $this->distributionRepository->find($distribution->getId()) ?? throw new \LogicException('The distribution was just made.');
                $mission = $missions->give($distribution, $key, true, $this->clock->now());
                if (null !== $mission) {
                    $io->writeln(\sprintf('  Mission « %s » donnée à %s', $mission->getTitle(), $distribution->getSchoolClass()->getName()));
                }
            }
        }

        return $made;
    }

    /**
     * The two mock exams of `fixtures/demo/exams.yaml` (step 6.5a) prepared in each second-year class with
     * a teacher, by that teacher: E42 on the first template, given its start three hours ago and finished,
     * E5 on the year's, waiting for its start. An exam already prepared is left as it is.
     */
    private function sitExams(SymfonyStyle $io): void
    {
        $this->entityManager->clear();
        $year = $this->years->findCurrent() ?? throw new \LogicException('The current year exists.');
        $templates = array_filter(['quarter' => $this->installer->findTemplate(), 'year' => $this->installer->findYearTemplate()]);
        foreach ($this->classes->findByYear($year) as $class) {
            $author = $this->authorOf($class);
            if (ClassLevel::Second !== $class->getLevel() || null === $author || [] === $this->enrolments->findByClass($class)) {
                continue;
            }
            foreach ($this->exams->install($class, $author, $templates, $this->clock->now()) as $line) {
                $io->writeln('  '.$line);
            }
        }
    }

    /** The class's first teacher by name: who follows the missions given to its distribution. */
    private function authorOf(SchoolClass $class): ?User
    {
        return ($this->teachers->findByClass($class)[0] ?? null)?->getTeacher();
    }

    /** Makes the distribution's copies now; answers how many dossiers it made. */
    private function distribute(Distribution $distribution, SymfonyStyle $io): int
    {
        $made = 0;
        foreach ($this->copies->findPendingIds($distribution) as $copy) {
            $this->runner->make($copy, $this->clock->now());
        }
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            if (null !== $copy->getDossier()) {
                ++$made;
                $io->writeln(\sprintf('  %s : %s', $distribution->getSchoolClass()->getName(), Distributions::holderOf($copy)));
            } else {
                $io->warning(\sprintf('%s : %s', Distributions::holderOf($copy), (string) $copy->getFailure()));
            }
        }

        return $made;
    }

    private function sharesOne(User $student, Dossier $template): bool
    {
        foreach ($this->dossiers->findForStudent($student) as $dossier) {
            if (DossierKind::Group === $dossier->getKind() && $dossier->getSourceTemplate() === $template) {
                return true;
            }
        }

        return false;
    }
}
