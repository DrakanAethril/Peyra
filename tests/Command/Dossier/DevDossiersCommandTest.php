<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\SageDeposit;
use App\Enum\Exam\ExamEventKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\SageDepositState;
use App\Repository\Analytics\CostStudyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Repository\Mission\SageMissionCorrespondenceRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Exam\ExamLocks;
use App\Service\Mission\AnswerKey\DemoExams;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:dev:dossiers gives each student placed this year their own Menuiserie Vasseur, once, through a
 * distribution whose author is the class's teacher (review 2.12a): never a distribution nobody follows;
 * the distribution plays the mission of lot 2 with its answer key (review 2.12b); a first-year class
 * also plays « Avril sur Sage » on a second distribution (step 8.9).
 */
final class DevDossiersCommandTest extends KernelTestCase
{
    public function testEachPlacedStudentGetsOneDossier(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:dev:dossiers'));
        // As in development, the millésimes are installed first: the demonstration's DPAE reads them (step 4.2b).
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-01-01');
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $year->markCurrent();
        $class = new SchoolClass($year, 'BTS CG 1', ClassLevel::First, $at);
        $manon = new User('uid:manon', 'manon.chevalier', 'Manon Chevalier', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
        $nathan = new User('uid:nathan', 'nathan.roux', 'Nathan Roux', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
        foreach ([$year, $class, $manon, $nathan, new Enrolment($manon, $class, EnrolmentOrigin::Directory, $at, null), new Enrolment($nathan, $class, EnrolmentOrigin::Directory, $at, null)] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        // Without a teacher in the class, nothing is distributed: a distribution always has its author.
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('aucun enseignant dans la classe', $tester->getDisplay());
        self::assertSame([], self::getContainer()->get(DossierRepository::class)->findForStudent($manon));

        $durand = new User('uid:durand', 'prof.durand', 'Sophie Durand', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        // The install cleared the entity manager: the class is read again.
        $class = $entityManager->find(SchoolClass::class, $class->getId()) ?? throw new \LogicException('The class exists.');
        $entityManager->persist($durand);
        $entityManager->persist(new TeacherClass($durand, $class, $at, null));
        $entityManager->flush();
        self::assertSame(0, $tester->execute([]));
        // Each student's Menuiserie Vasseur, then a second one for « Avril sur Sage » (step 8.9), then one for each payroll
        // mission of lot 9 (M4-A and M4-B, step 9A.15), the case of the accounting firm for its M1 (step 9B.8) and its M3 (step 9B.9),
        // the design office's resignation (step 9C.8) and its M3 (step 9C.9); and the three first-year missions of the simulated DSN (step 13.6),
        // and the inn's M3 (step 9D.C) and the grocer's (step 9E.D).
        self::assertStringContainsString('26 dossiers créés', $tester->getDisplay());
        self::assertStringContainsString('Mission « Paie d’avril : saison fiscale et arrêt maladie » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringContainsString('Mission « La TVA sur les encaissements » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringContainsString('Mission « Prestations à l’étranger » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringContainsString('Mission « Ticket Z, taxe de séjour et TVA de mars » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringContainsString('Mission « La TVA d\'un commerce à trois taux » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringNotContainsString('Paie de décembre', $tester->getDisplay(), 'The grocer’s M1 is a second-year mission.');
        self::assertStringNotContainsString('Inventaire et ratio', $tester->getDisplay(), 'The inn’s M4 is a second-year mission.');
        self::assertStringNotContainsString('Paie de juillet', $tester->getDisplay(), 'The inn’s M1 is a second-year mission.');
        self::assertStringNotContainsString('Rentabilité par pôle', $tester->getDisplay(), 'M4 is a second-year mission.');
        self::assertStringNotContainsString('En-cours et marges', $tester->getDisplay(), 'Alvéole’s M4 is a second-year mission.');
        self::assertStringNotContainsString('Départ à la retraite', $tester->getDisplay(), 'M2 is a second-year mission.');
        self::assertStringContainsString('Mission « Démission d’un cadre » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringNotContainsString('Paie d’août', $tester->getDisplay(), 'Alvéole’s M1 is a second-year mission.');
        self::assertStringNotContainsString('un rejet à traiter', $tester->getDisplay(), 'Alvéole’s DSN is a second-year mission.');
        self::assertStringContainsString('Mission « Avril sur Sage » donnée à BTS CG 1 (Vasseur sur Sage)', $tester->getDisplay());
        self::assertStringContainsString('Mission « Octobre : heures supplémentaires et maladie » donnée à BTS CG 1', $tester->getDisplay());
        self::assertStringContainsString('Mission « Embauche et premier bulletin » donnée à BTS CG 1', $tester->getDisplay());
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Chaque étudiant placé a déjà son dossier', $tester->getDisplay());
        self::assertStringNotContainsString('donnée', $tester->getDisplay(), 'Run twice, it gives nothing again.');

        $manon = $entityManager->find(User::class, $manon->getId()) ?? throw new \LogicException('Manon exists.');
        $dossiers = self::getContainer()->get(DossierRepository::class)->findForStudent($manon);
        self::assertCount(13, $dossiers);
        // The case's dossier sorts before Vasseur's by name: what follows reads Vasseur's.
        $dossiers = self::vasseur($dossiers);
        self::assertSame($year->getId(), $dossiers[0]->getSchoolYear()?->getId(), 'The install clears the entity manager: compared by id.');
        self::assertTrue($dossiers[0]->getSourceTemplate()?->isTemplate());
        $distributions = self::getContainer()->get(DistributionRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(13, $distributions);
        self::assertSame(['demo-sage-'.$class->getId(), 'demo-payroll-october-'.$class->getId(), 'demo-payroll-hire-'.$class->getId(), 'demo-payroll-dsn-'.$class->getId(), 'demo-payroll-fixed-term-end-'.$class->getId()], array_map(static fn ($distribution): ?string => $distribution->getLaunchKey(), \array_slice($distributions, 1, 5)));
        foreach ([6 => 'payroll', 7 => 'payroll', 8 => 'payroll', 9 => 'mission', 10 => 'mission', 11 => 'mission', 12 => 'mission'] as $rank => $kind) {
            self::assertMatchesRegularExpression('/^demo-'.$kind.'-[0-9a-f]{12}-'.$class->getId().'$/', (string) $distributions[$rank]->getLaunchKey());
        }
        self::assertSame('prof.durand', $distributions[0]->getAuthor()?->getLogin(), 'The class’s teacher follows it.');

        // Review 2.12b: the mission of lot 2 (mission.yaml) given once, its answer key played - the
        // five invoices of April posted, the doublon set aside -, the dossier moved to 10/04/2026,
        // and the first student of the class handing it in after playing it well.
        $assignments = self::getContainer()->get(MissionAssignmentRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(13, $assignments);
        self::assertSame(['Avril, de la pièce à l’écriture', 'Avril sur Sage', 'Octobre : heures supplémentaires et maladie', 'Embauche et premier bulletin', 'Déposer la DSN d’août', 'Fin de CDD : signalement et attestation', 'Démission d’un cadre', 'Paie d’avril : saison fiscale et arrêt maladie', 'Signaler un arrêt de travail', 'Prestations à l’étranger', 'Ticket Z, taxe de séjour et TVA de mars', 'La TVA d\'un commerce à trois taux', 'La TVA sur les encaissements'], array_map(static fn ($assignment): string => $assignment->getMission()->getTitle(), $assignments));
        self::assertSame('Avril, de la pièce à l’écriture', $assignments[0]->getMission()->getTitle());
        $answerKey = self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($assignments[0]->getMission());
        self::assertTrue($answerKey?->isRecorded());
        self::assertCount(5, $answerKey->getEntries());
        self::assertSame('2026-04-10', $dossiers[0]->getDossierDate()->format('Y-m-d'));
        self::assertTrue(self::getContainer()->get(MissionProgressRepository::class)->findOneFor($assignments[0], $dossiers[0])?->isSubmitted());

        // Step 8.9: « Avril sur Sage » on the second distribution, its answer key imported from the right
        // export; Manon deposited the right export, the teacher the one with errors for Nathan through the
        // batch; the sawmill SCIEHF decided as F0001, then both deposits read again with it.
        $sage = $assignments[1];
        self::assertSame(['Avril sur Sage', true, $distributions[1]->getId()], [$sage->getMission()->getTitle(), $sage->getMission()->isOnSage(), $sage->getDistribution()->getId()]);
        self::assertCount(5, self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($sage->getMission())?->getEntries() ?? []);
        $deposits = self::getContainer()->get(SageDepositRepository::class)->findLatestOfMission((int) $sage->getMission()->getId());
        usort($deposits, static fn (SageDeposit $a, SageDeposit $b): int => strcmp($a->getCopy()->getOwner()?->getLogin() ?? '', $b->getCopy()->getOwner()?->getLogin() ?? ''));
        self::assertSame([['manon.chevalier', 'manon.chevalier', SageDepositState::Ready], ['nathan.roux', 'prof.durand', SageDepositState::Ready]], array_map(static fn (SageDeposit $deposit): array => [$deposit->getCopy()->getOwner()?->getLogin(), $deposit->getDepositedBy()->getLogin(), $deposit->getState()], $deposits));
        $report = $deposits[1]->getReport();
        self::assertSame([5, []], [$report['written'], $report['created']['thirdParties']], 'SCIEHF is F0001 after the reimport: nothing created.');
        self::assertCount(1, self::getContainer()->get(SageMissionCorrespondenceRepository::class)->findOfMission($sage->getMission()));
        self::assertSame('2026-04-10', $deposits[0]->getCopy()->getDossierDate()->format('Y-m-d'));
    }

    /**
     * Review 5.8: a second-year class plays the two missions of lot 5 (second_year_missions.yaml) instead
     * of lot 2's - the SQL mission, then the costs, the latest given; their answer keys recorded (the
     * three queries; the study written in the copy); the first student hands both in, the second keeps
     * missions.md's threshold and misses two queries of three, which the correction counts as gaps. Then
     * the class sits the two mock exams of lot 6 (exams.yaml, step 6.5a): E42 started three hours ago and
     * finished - Camille at + 33 % from her fiche, Nathan's six minutes of cut and five given back, one
     * hand-in, the others' deadlines written -, E5 prepared and waiting for its start.
     */
    public function testTheSecondYearPlaysTheMissionsOfLotFive(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:dev:dossiers'));
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-01-01');
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $year->markCurrent();
        $class = new SchoolClass($year, 'BTS CG 2', ClassLevel::Second, $at);
        $lea = new User('uid:lea', 'lea.boyer', 'Léa Boyer', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
        $camille = new User('uid:camille', 'camille.dufour', 'Camille Dufour', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
        $nathan = new User('uid:nathan', 'nathan.mercier', 'Nathan Mercier', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
        $martin = new User('uid:martin', 'prof.martin', 'Jean-Pierre Martin', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], $at);
        foreach ([$year, $class, $lea, $camille, $nathan, $martin, new Enrolment($lea, $class, EnrolmentOrigin::Directory, $at, null), new Enrolment($camille, $class, EnrolmentOrigin::Directory, $at, null), new Enrolment($nathan, $class, EnrolmentOrigin::Directory, $at, null), new TeacherClass($martin, $class, $at, null)] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        $before = new \DateTimeImmutable();
        self::assertSame(0, $tester->execute([]));
        $after = new \DateTimeImmutable();
        self::assertStringContainsString('Mission « Coût de revient et seuil de rentabilité » donnée à BTS CG 2', $tester->getDisplay());

        $assignments = self::getContainer()->get(MissionAssignmentRepository::class)->findBy([], ['id' => 'ASC']);
        // Then the year's template with the two missions of lot 3 (review 3.9), a distribution of its own.
        // The electronic invoicing, Vasseur's, the design office's (step 9C.9b) then the accounting firm's (step 9B.9b), the inn's (step 9D.C) and the grocer's (step 9E.D) among them in slug order.
        // Then the two mock exams of lot 6 (step 6.5a), each its own distribution and assignment.
        self::assertSame(['Requêtes SQL sur le dossier', 'Coût de revient et seuil de rentabilité', 'Paie d’août : congés, prime de vacances et forfaits', 'Embauche d’une ingénieure débutante', 'DSN de septembre : un rejet à traiter', 'Paie de juillet : 39 heures, repas et 14 juillet', 'Saisonniers et arrêt maladie : la paie de septembre', 'Paie de décembre : prime annuelle, pause payée et heures des fêtes', 'Arrêt maladie et passage du niveau A au niveau B', 'Départ à la retraite et embauche', 'TVA du mois', 'Travaux d’inventaire et clôture', 'En-cours et marges par affaire', 'Inventaire et ratio de coût matière', 'Inventaire, démarque et remise de fin d\'année', 'Rentabilité par pôle et par client', 'Émettre et suivre ses factures électroniques', 'Recevoir des factures électroniques et transmettre l’e-reporting', 'Émettre et suivre ses factures électroniques', 'Recevoir des factures électroniques et transmettre l’e-reporting', 'Facturer un séminaire à une entreprise', 'E-reporting des tickets Z et factures reçues', 'Facturer un client en compte', 'E-reporting des tickets Z et factures reçues', 'Émettre et suivre ses factures électroniques', 'Recevoir des factures électroniques et transmettre l’e-reporting', 'Épreuve blanche E42 : clôture de mars', 'Épreuve blanche E5 : analyse et prévisions 2026'], array_map(static fn ($assignment): string => $assignment->getMission()->getTitle(), $assignments));
        $answerKeys = self::getContainer()->get(MissionAnswerKeyRepository::class);
        self::assertCount(3, $answerKeys->findOneByMission($assignments[0]->getMission())?->getQueries() ?? []);
        $copy = $answerKeys->findOneByMission($assignments[1]->getMission())?->getDossier() ?? throw new \LogicException('The answer key is played.');
        $studies = self::getContainer()->get(DossierContext::class)->within($copy, static fn (): array => array_map(static fn ($study): string => $study->getLabel(), self::getContainer()->get(CostStudyRepository::class)->findBy([], ['id' => 'ASC'])));
        self::assertContains('Coûts du premier trimestre (corrigé)', $studies);

        $lea = $entityManager->find(User::class, $lea->getId()) ?? throw new \LogicException('Léa exists.');
        $camille = $entityManager->find(User::class, $camille->getId()) ?? throw new \LogicException('Camille exists.');
        $leaDossier = self::vasseur(self::getContainer()->get(DossierRepository::class)->findForStudent($lea))[0];
        $camilleDossier = self::vasseur(self::getContainer()->get(DossierRepository::class)->findForStudent($camille))[0];
        $progress = self::getContainer()->get(MissionProgressRepository::class);
        // Ranked by their sort name, « Camille Dufour » then « Léa Boyer » here (no directory surname).
        self::assertTrue($progress->findOneFor($assignments[0], $camilleDossier)?->isSubmitted());
        self::assertTrue($progress->findOneFor($assignments[1], $camilleDossier)?->isSubmitted());
        self::assertTrue($progress->findOneFor($assignments[0], $leaDossier)?->isSubmitted());
        self::assertSame('Coût de revient et seuil de rentabilité', self::getContainer()->get(CurrentMission::class)->of($leaDossier)?->getTitle(), 'The latest given is played.');

        $corrections = self::getContainer()->get(SqlCorrections::class);
        self::assertSame(0, SqlCorrections::misses($corrections->compare($assignments[0], $camilleDossier)));
        self::assertSame(2, SqlCorrections::misses($corrections->compare($assignments[0], $leaDossier)), 'Seven clients where five are asked, and no query for the payment delay.');

        // The copies' list keeps a handed-in copy's count, read at its « Rendu » point (step 7.5): the
        // second reading writes no base.
        $pool = self::getContainer()->get(self::sqlCorrectionsPool());
        self::assertInstanceOf(ArrayAdapter::class, $pool);
        $pool->clear();
        self::assertSame(0, $corrections->missesOf($assignments[0], $camilleDossier));
        self::assertSame(2, $corrections->missesOf($assignments[0], $leaDossier));
        $kept = array_map(static fn (mixed $value): mixed => \is_string($value) ? unserialize($value) : $value, array_values($pool->getValues()));
        self::assertSame([0, 2], $kept, 'Both copies are handed in: both counts are kept.');
        self::assertSame(2, $corrections->missesOf($assignments[0], $leaDossier), 'Read back from what was kept.');

        $this->assertTheMockExams($tester, $class, $before, $after);
    }

    /**
     * @param list<Dossier> $dossiers
     *
     * @return list<Dossier>
     */
    private static function vasseur(array $dossiers): array
    {
        return array_values(array_filter($dossiers, static fn (Dossier $dossier): bool => 'Menuiserie Vasseur' === $dossier->getSourceTemplate()?->getCompany()->getDenomination()));
    }

    /**
     * The two mock exams of exams.yaml as app:dev:dossiers leaves them (step 6.5a). The command reads
     * its clock somewhere between $before and $after - four minutes apart in CI, where a bound read
     * after the run failed (step 6.5b).
     */
    private function assertTheMockExams(CommandTester $tester, SchoolClass $class, \DateTimeImmutable $before, \DateTimeImmutable $after): void
    {
        $container = self::getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $container->get(ExamLocks::class)->reset();
        $sessions = $container->get(ExamSessionRepository::class);
        $e42 = $sessions->findOneByPrepareKey(DemoExams::prepareKey('e42', $class)) ?? throw new \LogicException('E42 is prepared.');
        $e5 = $sessions->findOneByPrepareKey(DemoExams::prepareKey('e5', $class)) ?? throw new \LogicException('E5 is prepared.');
        self::assertSame(['Épreuve blanche E42', 'Épreuve blanche E5'], [$e42->getTitle(), $e5->getTitle()]);
        $answerKeys = $container->get(MissionAnswerKeyRepository::class);
        $key42 = $answerKeys->findOneByMission($e42->getMission());
        self::assertTrue($key42?->isRecorded());
        // Step 10.Q: `vat` waits for March's brouillard, so the answer validates its ten entries first (12 = 1 + 10 + 1).
        self::assertCount(12, $key42->getEntries(), 'The bank’s commission, the ten entries of March validated, the liquidation of March’s VAT.');
        // The return then counts March's whole VAT: a credit of 9 864 € (9 864,38 in the books, the CA3 in whole euros),
        // where `[vat]` alone counted the validated entries only (10 888,78) before 10.Q.
        $credit = [];
        foreach ($key42->getEntries() as $entry) {
            foreach ($entry['lines'] as $line) {
                if ('445670' === $line['account']) {
                    $credit[] = $line['debit'];
                }
            }
        }
        self::assertSame([986400], $credit);
        self::assertCount(1, $key42->getQueries());
        self::assertSame([0, 1], [\count($answerKeys->findOneByMission($e5->getMission())?->getEntries() ?? []), \count($answerKeys->findOneByMission($e5->getMission())?->getQueries() ?? [])]);

        $now = new \DateTimeImmutable();
        $candidates = [];
        foreach ($container->get(ExamCandidateRepository::class)->findBySession($e42) as $candidate) {
            $candidates[$candidate->getStudent()->getLogin()] = $candidate;
        }
        self::assertCount(3, $candidates);
        foreach ($candidates as $candidate) {
            self::assertTrue(ExamLocks::timeOf($candidate, $now)->isFinished(), $candidate->getStudent()->getLogin().' is done.');
            self::assertNotNull($candidate->getSettledAt(), 'Every end is written.');
            $started = $candidate->getStartedAt()?->getTimestamp() ?? 0;
            self::assertGreaterThanOrEqual($before->getTimestamp() - 180 * 60 - 60, $started, 'Started three hours before the installation, to the minute.');
            self::assertLessThanOrEqual($after->getTimestamp() - 180 * 60, $started, 'Started three hours before the installation, to the minute.');
        }
        // Camille's extra time is her fiche's; ranked first here, she plays the answer and hands in.
        self::assertSame([33, 33], [$candidates['camille.dufour']->getExtraTimePercent(), $candidates['camille.dufour']->getStudent()->getExtraTimePercent()]);
        self::assertSame(['camille.dufour'], array_keys(array_filter($candidates, static fn (ExamCandidate $candidate): bool => null !== $candidate->getSubmittedAt())));
        self::assertSame([[5, 'Coupure du réseau de son poste, signalée en salle : temps rendu.']], array_map(static fn ($extension): array => [$extension->getMinutes(), $extension->getReason()], $candidates['nathan.mercier']->getExtensions()));
        self::assertSame(125 * 60, (ExamLocks::timeOf($candidates['nathan.mercier'], $now)->deadline ?? 0) - ($candidates['nathan.mercier']->getStartedAt()?->getTimestamp() ?? 0), 'Two hours and the five minutes given back.');

        $events = $container->get(ExamEventRepository::class)->findBySession($e42);
        $count = static fn (ExamEventKind $kind): int => \count(array_filter($events, static fn ($event): bool => $kind === $event->getKind()));
        self::assertSame(
            ['prepared' => 1, 'copies' => 3, 'started' => 1, 'first seen' => 3, 'seen again' => 1, 'extended' => 1, 'submitted' => 1, 'time up' => 2],
            ['prepared' => $count(ExamEventKind::Prepared), 'copies' => $count(ExamEventKind::CopyReady), 'started' => $count(ExamEventKind::Started), 'first seen' => $count(ExamEventKind::FirstSeen), 'seen again' => $count(ExamEventKind::SeenAgain), 'extended' => $count(ExamEventKind::Extended), 'submitted' => $count(ExamEventKind::Submitted), 'time up' => $count(ExamEventKind::TimeUp)],
        );
        $seenAgain = array_values(array_filter($events, static fn ($event): bool => ExamEventKind::SeenAgain === $event->getKind()))[0];
        self::assertSame(['nathan.mercier', 6], [$seenAgain->getCandidate()?->getStudent()->getLogin(), $seenAgain->getDetails()['minutes'] ?? null]);

        // The query: right for Camille, the lettering forgotten for Léa.
        $corrections = $container->get(SqlCorrections::class);
        self::assertSame(0, SqlCorrections::misses($corrections->compare($e42->getAssignment(), $candidates['camille.dufour']->getDossier() ?? throw new \LogicException('Made.'))));
        self::assertSame(1, SqlCorrections::misses($corrections->compare($e42->getAssignment(), $candidates['lea.boyer']->getDossier() ?? throw new \LogicException('Made.'))));

        // E5 waits for its start, every copy made.
        foreach ($container->get(ExamCandidateRepository::class)->findBySession($e5) as $candidate) {
            self::assertFalse($candidate->hasStarted());
            self::assertNotNull($candidate->getDossier());
        }

        // Run again, nothing is prepared twice.
        self::assertSame(0, $tester->execute([]));
        self::assertStringNotContainsString('préparée', $tester->getDisplay());
    }

    /**
     * Declared `string` on purpose: PHPStan reads the dev container, where the pool stores to the
     * filesystem; the test one is an array (config/packages/cache.yaml).
     */
    private static function sqlCorrectionsPool(): string
    {
        return 'peyra.sql_corrections';
    }
}
