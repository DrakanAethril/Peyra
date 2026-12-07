<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\PayrollCorrections;
use App\Service\Mission\Correction\PayrollGap;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The payroll of a mission corrected by comparison (step 9A.12; lot 9 § 2.11 and 4.6), on Menuiserie Vasseur under
 * IDCC 3222: the template employs Karim Benali (S001, N3E2); in the answer key's copy the teacher hires Élodie Masson
 * (S002) as an agent de maîtrise at TAM-N6E1 on a trial of 3 months (article 14 of the text of 19 January 2017). The
 * student hires her at TAM-N5E3 on a trial of 4 months - the cadres' duration, which the fiche lets through at the
 * « Avertissements » level only. The answer key records S002 alone: S001 was left as the template gave it. The teacher's
 * copy screen shows both gaps under « Paie ».
 */
final class PayrollCorrectionsTest extends WebTestCase
{
    use SavesDossiers;

    public function testAWrongLevelAndATooLongTrialAreGaps(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $teacher = self::user('prof.paie.corrige', AccountKind::Teacher);
        $student = self::user('etu.paie.corrige', AccountKind::Student);
        $entityManager->persist($teacher);
        $entityManager->persist($student);
        $container->get(RegulatorySync::class)->run($at);

        $template = $this->savedDossier(DossierKind::Template, $teacher);
        $context->within($template, function () use ($template, $entityManager, $container): void {
            $establishment = new PayrollEstablishment($template, '8.69', '2.1', null, '151.67');
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222') ?? throw new \LogicException('Installed by the sync.'));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $this->hire($template, 'S001', 'Benali', 'Karim', 'N3E2', '2 mois', 'Menuisier');
        });
        $context->reset();

        $mission = $container->get(MissionSheet::class)->create($template, 'Embauche', $teacher, $at);
        $answerKeys = $container->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $teacher, $at);
        $context->within($copy, fn () => $this->hire($copy, 'S002', 'Masson', 'Élodie', 'TAM-N6E1', '3 mois', 'Cheffe d’atelier'));
        $key = $answerKeys->record($mission, $teacher, $at);
        self::assertSame(['S002'], array_column($key->getPayroll() ?? [], 'number'), 'S001, left as the template gave it, is not expected');
        self::assertSame([['level' => 'TAM-N6E1', 'trialPeriod' => '3 mois', 'exit' => null, 'indemnity' => null]], array_map(static fn (array $fact): array => array_intersect_key($fact, array_flip(['level', 'trialPeriod', 'exit', 'indemnity'])), $key->getPayroll() ?? []));

        [$dossier, $distribution] = $this->studentDossier($template, $teacher, $student, $at);
        $assignment = $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+1 week'), $teacher, $at);
        $context->within($dossier, function () use ($dossier): void {
            self::assertNull($this->hire($dossier, 'S002', 'Masson', 'Élodie', 'TAM-N5E3', '4 mois', 'Cheffe d’atelier', true), 'refused at the levels that block (article 14: 3 months)');
            $this->hire($dossier, 'S002', 'Masson', 'Élodie', 'TAM-N5E3', '4 mois', 'Cheffe d’atelier');
        });
        $context->reset();

        $comparison = $container->get(PayrollCorrections::class)->compare($assignment, $dossier);
        self::assertNotNull($comparison);
        self::assertSame([
            ['level', 'TAM-N6E1', 'TAM-N5E3'],
            ['trialPeriod', '3 mois', '4 mois'],
        ], array_map(static fn (PayrollGap $gap): array => [$gap->point, $gap->expected, $gap->found], $comparison->gaps));
        self::assertSame([2, 0], [$comparison->expectedCount, $comparison->conformingCount]);

        $board = $container->get(MissionCorrections::class)->read($assignment, $at);
        self::assertCount(1, $board->copies);
        self::assertEquals($comparison->gaps, $board->copies[0]->payroll?->gaps);
        $texts = array_column($board->copies[0]->gaps, 'text');
        self::assertContains('Paie · S002 Élodie Masson · niveau : TAM-N6E1 attendu, TAM-N5E3 saisi.', $texts);
        self::assertContains('Paie · S002 Élodie Masson · période d’essai : 3 mois attendu, 4 mois saisi.', $texts);

        $client->loginUser($teacher, 'main');
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction/'.$dossier->getId());
        self::assertResponseIsSuccessful();
        $section = (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $crawler->filter('section[aria-label="Paie"]')->text());
        self::assertStringContainsString('0 point conforme sur 2', $section);
        self::assertStringContainsString('S002 Élodie Masson Niveau TAM-N6E1 TAM-N5E3', $section);
        self::assertStringContainsString('Période d’essai 3 mois 4 mois', $section);
    }

    /** Hires one employee in the dossier; with `$checkAgreement`, only checks the fiche as the blocking levels do. */
    private function hire(Dossier $dossier, string $number, string $lastName, string $firstName, string $level, string $trialPeriod, string $job, bool $checkAgreement = false): ?object
    {
        $sheet = static::getContainer()->get(EmployeeSheet::class);
        $draft = new EmployeeDraft();
        [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = [$number, $lastName, $firstName, 'F', '1990-04-02'];
        [$draft->contractType, $draft->hiredOn, $draft->trialPeriod, $draft->agreementLevel] = ['permanent', '2026-03-02', $trialPeriod, $level];
        [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime] = [$job, '', 'non_executive', 'full_time'];
        $draft->baseSalary = 250_000;
        $fields = $sheet->check($draft, $dossier, null, false, $checkAgreement);
        if ($checkAgreement) {
            return $fields;
        }
        $employee = $sheet->create($dossier, $fields ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        return $employee;
    }

    /** @return array{Dossier, Distribution} the template copied for the student, as a distribution makes it */
    private function studentDossier(Dossier $template, User $teacher, User $student, \DateTimeImmutable $at): array
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $year = new SchoolYear(new \DateTimeImmutable('2037-09-01'), new \DateTimeImmutable('2038-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 paie '.$student->getLogin(), ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $dossier = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, $at, $teacher);
        $entityManager->persist($dossier);
        $entityManager->flush();
        $container->get(DossierCopier::class)->copy($template, $dossier, CopyKind::Template);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), $at);
        $line = DistributionCopy::forStudent($distribution, $student);
        $line->markReady($dossier, $at);
        $entityManager->persist($distribution);
        $entityManager->persist($line);
        $entityManager->flush();

        return [$dossier, $distribution];
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
