<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\Mission\PositioningLevel;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\SocialFilingComparison;
use App\Service\Mission\Correction\SocialFilingCorrections;
use App\Service\Mission\Correction\SocialFilingGap;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionDetections;
use App\Service\Payroll\Filing\FiledLeave;
use App\Service\Payroll\Filing\FiledSickLeave;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SocialFilingFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The social filings of a mission corrected by comparison (lot 13, step 13.5). The template holds, filed by nobody, the
 * DSN of March 2026 (DSN-2026-000001); in the answer key's copy the teacher reports the leave of Paul Martin (S001) from
 * 10 to 20/03, due on 17/03. That leave alone is expected, and the filing of the starting point ticks no student's task.
 */
final class SocialFilingCorrectionsTest extends WebTestCase
{
    use SavesDossiers;
    use SocialFilingFixtures;

    private KernelBrowser $client;
    private \DateTimeImmutable $at;
    private User $teacher;
    private User $student;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->at = new \DateTimeImmutable('2026-11-28 10:00');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->teacher = self::user('prof.dsn.corrige', AccountKind::Teacher));
        $entityManager->persist($this->student = self::user('etu.dsn.corrige', AccountKind::Student));
        $entityManager->flush();
    }

    public function testTheTeacherReadsEachGapAndTheStudentNothing(): void
    {
        [$template, $mission] = $this->mission(true);
        $key = $this->record($mission, fn (Dossier $copy) => $this->persist($this->leave($copy, 'DSN-2026-000002')));
        self::assertSame(['DSN-2026-000001'], array_column($key->getSocialFilingBaseline(), 'number'));
        self::assertSame([['DSN-2026-000002', 'sick_leave', 'S001', 'Paul Martin', '2026-03-10', '2026-03-17']], array_map(static fn (array $fact): array => [$fact['number'], $fact['nature'], $fact['employee'], $fact['name'], $fact['filedOn'], $fact['dueOn']], $key->getSocialFilings() ?? []));
        [$dossier, $assignment] = $this->give($template, $mission);

        // Nothing filed: the leave is missing, the DSN of the starting point is neither expected nor in excess.
        $comparison = $this->compare($assignment, $dossier);
        self::assertSame(['missing'], array_map(static fn (SocialFilingGap $gap): string => $gap->point, $comparison->gaps ?? []));
        self::assertSame([], $comparison->extra ?? null);
        self::assertSame([MissionTaskCheck::DsnFiled->value => false, MissionTaskCheck::EventReported->value => false], $this->tasks($dossier), 'Le dépôt du dossier de départ ne coche rien.');

        // Rejected, then reported late with a wrong last day worked, and a DSN nobody asked for.
        $this->within($dossier, function () use ($dossier): void {
            $this->persist($this->leave($dossier, 'DSN-2026-000002', rejected: true));
        });
        self::assertFalse($this->tasks($dossier)[MissionTaskCheck::EventReported->value]);
        $this->within($dossier, function () use ($dossier): void {
            $this->persist($this->leave($dossier, 'DSN-2026-000003', '2026-03-08', '2026-03-19'));
            $this->persist(new SocialFiling($dossier, SocialFilingNature::Monthly, new \DateTimeImmutable('2026-02-01'), null, 'DSN-2026-000004', 1, null, self::filingContent()->toArray(), new \DateTimeImmutable('2026-03-15'), new \DateTimeImmutable('2026-03-15'), [], $this->student));
        });
        self::assertSame([MissionTaskCheck::DsnFiled->value => true, MissionTaskCheck::EventReported->value => true], $this->tasks($dossier), 'Fait, même faux : la tâche ne dit pas si c’est juste.');

        $board = static::getContainer()->get(MissionCorrections::class)->read($assignment, $this->at);
        $copy = $board->copies[0];
        $texts = array_column($copy->gaps, 'text');
        self::assertSame([
            'Signalement d’arrêt de travail · S001 Paul Martin : fait le 19/03/2026, hors délai (échéance le 17/03/2026).',
            'Signalement d’arrêt de travail · S001 Paul Martin : dernier jour travaillé le 08/03/2026 au lieu du 09/03/2026.',
        ], $texts);
        self::assertSame([PositioningLevel::NotAcquired, null], [$copy->proposalFor('A4.2'), $copy->proposalFor('A1.2')], 'Sur P4 seulement.');

        $page = '/teacher/missions/'.$assignment->getId().'/correction/'.$dossier->getId();
        $this->client->loginUser($this->teacher, 'main');
        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucune écriture attendue, aucune écriture saisie.', $crawler->filter('main')->text());
        $section = $crawler->filter('section[aria-label="Déclarations sociales"]')->text();
        self::assertStringContainsString('0 sur 1 signalement conforme', $section);
        self::assertStringContainsString('Hors délai échéance le 17/03/2026 le 19/03/2026', $section);
        self::assertStringContainsString('Dernier jour travaillé 09/03/2026 08/03/2026', $section);
        self::assertStringContainsString('En plus du corrigé, sans compter : DSN-2026-000004 DSN de février 2026.', $section);
        self::assertStringContainsString('Rejeté par le portail, sans rien retirer : DSN-2026-000002 Signalement d’arrêt de travail · S001 Paul Martin.', $section);
        self::assertSelectorExists('a[href="/d/'.$dossier->getId().'/payroll/social-portal/filings/DSN-2026-000004"]');
        $this->client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '— 2 Non acquis');
        $this->client->request('GET', '/teacher/library/missions/'.$mission->getId().'/answer-key');
        self::assertSelectorTextContains('main', 'Signalement d’arrêt de travail · S001 Paul Martin, dépôt du 10/03/2026');

        // Never the student's: neither the page, nor their mission, nor - once published - the gaps, which they are told the teacher reads.
        $this->client->loginUser($this->student, 'main');
        $this->client->request('GET', $page);
        self::assertResponseStatusCodeSame(404);
        $received = '/d/'.$dossier->getId().'/mission/'.$assignment->getId().'/correction';
        $this->client->request('GET', $received);
        self::assertResponseStatusCodeSame(404);
        foreach (['/d/'.$dossier->getId(), '/d/'.$dossier->getId().'/search?q=Martin', '/d/'.$dossier->getId().'/search?q=DSN', '/d/'.$dossier->getId().'/search?q=corrig'] as $address) {
            $this->client->request('GET', $address);
            self::assertResponseIsSuccessful($address);
            self::assertStringNotContainsString('09/03/2026', (string) $this->client->getResponse()->getContent(), $address);
            self::assertStringNotContainsString('hors délai (', (string) $this->client->getResponse()->getContent(), $address);
        }
        static::getContainer()->get(MissionCorrections::class)->publish($this->fresh($assignment), $this->fresh($this->teacher), $this->at);
        $this->client->request('GET', $received);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Vos dépôts sur le portail social sont lus par votre enseignant');
        self::assertSelectorTextContains('main', 'Aucun écart dans les écritures.');
        self::assertSelectorTextNotContains('main', '09/03/2026');
    }

    public function testARightCopyShowsNoGap(): void
    {
        [$template, $mission] = $this->mission(true);
        $this->record($mission, function (Dossier $copy): void {
            $this->persist($this->leave($copy, 'DSN-2026-000002'));
        });
        [$dossier, $assignment] = $this->give($template, $mission);
        $this->within($dossier, function () use ($dossier): void {
            $this->persist($this->leave($dossier, 'DSN-2026-000002', rejected: true));
            $this->persist($this->leave($dossier, 'DSN-2026-000003', filedOn: '2026-03-17'));
        });

        $copy = static::getContainer()->get(MissionCorrections::class)->read($assignment, $this->at)->copies[0];
        self::assertSame([], $copy->gaps);
        self::assertSame(PositioningLevel::Mastered, $copy->proposalFor('A4.2'));
        $this->client->loginUser($this->teacher, 'main');
        $crawler = $this->client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction/'.$dossier->getId());
        self::assertStringContainsString('Les déclarations sociales attendues sont conformes.', $crawler->filter('main')->text());
        self::assertStringContainsString('1 sur 1 signalement conforme (dépôt, délai, dates saisies', $crawler->filter('section[aria-label="Déclarations sociales"]')->text());
    }

    /** An answer key recorded before step 13.5 holds neither column: nothing is compared, even once recorded again. */
    public function testAnOldAnswerKeyComparesNothing(): void
    {
        [$template, $mission] = $this->mission(false);
        $this->record($mission, static fn (): null => null);
        [$dossier, $assignment] = $this->give($template, $mission);
        $this->within($dossier, function () use ($dossier): void {
            $this->persist($this->leave($dossier, 'DSN-2026-000001'));
        });
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE mission_answer_key SET social_filings = NULL, social_filing_baseline = NULL WHERE mission_id = ?', [$mission->getId()]);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $key = static::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($mission) ?? throw new \LogicException('Recorded.');
        $entityManager->refresh($key);
        self::assertNull($key->getSocialFilings());
        self::assertNull($this->compare($assignment, $dossier));
        $this->client->loginUser($this->teacher, 'main');
        $page = '/teacher/missions/'.$assignment->getId().'/correction/'.$dossier->getId();
        $before = $this->client->request('GET', $page)->filter('main')->html();
        self::assertStringNotContainsString('sociale', $before);

        $again = static::getContainer()->get(AnswerKeys::class)->record($this->fresh($mission), $this->fresh($this->teacher), $this->at);
        self::assertSame([], $again->getSocialFilings());
        self::assertNull($this->compare($this->fresh($assignment), $this->fresh($dossier)));
        self::assertSame(self::stable($before), self::stable($this->client->request('GET', $page)->filter('main')->html()));
        $this->client->request('GET', '/teacher/library/missions/'.$mission->getId().'/answer-key');
        self::assertSelectorTextNotContains('main', 'Déclarations sociales');

        // The teacher who files in that old copy, then records it again, asks for it.
        $this->teacher = $this->fresh($this->teacher);
        $played = $this->fresh($key->getDossier() ?? throw new \LogicException('Played.'));
        $this->within($played, function () use ($played): void {
            $this->persist($this->leave($played, 'DSN-2026-000001'));
        });
        static::getContainer()->get(AnswerKeys::class)->record($this->fresh($mission), $this->teacher, $this->at);
        self::assertSame([], $this->compare($this->fresh($assignment), $this->fresh($dossier))?->gaps);
    }

    /** @return array{Dossier, Mission} the template, holding the DSN of March or nothing, and its mission aiming at P1 and P4 */
    private function mission(bool $withFiling): array
    {
        $container = static::getContainer();
        $template = $this->savedDossier(DossierKind::Template, $this->teacher);
        if ($withFiling) {
            $this->within($template, fn () => $this->persist(self::monthlyFiling($template, '2026-03-15')));
        }
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Arrêt de travail', $this->teacher, $this->at);
        $sheet->aimAt($mission, ['A1.2', 'A4.2'], $this->teacher);
        $sheet->setTasks($mission, [['title' => 'Signaler l’arrêt', 'instruction' => '', 'check' => 'event_reported'], ['title' => 'Déposer la DSN', 'instruction' => '', 'check' => 'dsn_filed']], $this->teacher);

        return [$template, $mission];
    }

    /** @param \Closure(Dossier): mixed $play */
    private function record(Mission $mission, \Closure $play): MissionAnswerKey
    {
        $answerKeys = static::getContainer()->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $this->teacher, $this->at);
        $this->within($copy, static fn (): mixed => $play($copy));

        return $answerKeys->record($mission, $this->teacher, $this->at);
    }

    /** @return array{Dossier, MissionAssignment} the template copied for the student, as a distribution makes it, and the mission given */
    private function give(Dossier $template, Mission $mission): array
    {
        $container = static::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $year = new SchoolYear(new \DateTimeImmutable('2037-09-01'), new \DateTimeImmutable('2038-08-31'), $this->at);
        $class = new SchoolClass($year, 'BTS CG 1 DSN', ClassLevel::First, $this->at);
        $dossier = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $this->student, $year, $this->at, $this->teacher);
        array_map($entityManager->persist(...), [$year, $class, $dossier]);
        $entityManager->flush();
        $container->get(DossierCopier::class)->copy($template, $dossier, CopyKind::Template);
        $distribution = new Distribution($template, $this->teacher, $class, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), $this->at);
        $line = DistributionCopy::forStudent($distribution, $this->student);
        $line->markReady($dossier, $this->at);
        array_map($entityManager->persist(...), [$distribution, $line]);
        $entityManager->flush();

        return [$dossier, $container->get(MissionAssignments::class)->give($mission, $distribution, $this->at->modify('+1 week'), $this->teacher, $this->at)];
    }

    private function compare(MissionAssignment $assignment, Dossier $dossier): ?SocialFilingComparison
    {
        return static::getContainer()->get(SocialFilingCorrections::class)->compare($assignment, $dossier);
    }

    /** @return array<string, bool> */
    private function tasks(Dossier $dossier): array
    {
        return $this->within($dossier, static fn (): array => static::getContainer()->get(MissionDetections::class)->of($dossier, [MissionTaskCheck::DsnFiled, MissionTaskCheck::EventReported]));
    }

    private function leave(Dossier $dossier, string $number, string $lastWorkedOn = '2026-03-09', string $filedOn = '2026-03-10', bool $rejected = false): SocialFiling
    {
        $day = new \DateTimeImmutable('2026-03-10');
        $event = new FiledSickLeave(self::filedEmployer(), self::filedPerson(), new FiledLeave($day, new \DateTimeImmutable($lastWorkedOn), false, new \DateTimeImmutable('2026-03-20'), $day));

        return new SocialFiling($dossier, SocialFilingNature::SickLeave, new \DateTimeImmutable('2026-03-01'), 'S001', $number, 1, null, $event->toArray(), new \DateTimeImmutable($filedOn), new \DateTimeImmutable('2026-03-17'), $rejected ? [SocialAnomaly::of(SocialAnomalyCode::NirMissing, 'Essai.')] : [], DossierKind::Student === $dossier->getKind() ? $this->student : $this->teacher);
    }

    private function persist(SocialFiling $filing): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($filing);
        $entityManager->flush();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function within(Dossier $dossier, \Closure $work): mixed
    {
        return static::getContainer()->get(DossierContext::class)->within($dossier, $work);
    }

    /**
     * The entity again, once a request has let go of it.
     *
     * @template T of User|Dossier|Mission|MissionAssignment
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(object $entity): object
    {
        return static::getContainer()->get(EntityManagerInterface::class)->find($entity::class, $entity->getId()) ?? throw new \LogicException('Written.');
    }

    /** A page without its tokens. */
    private static function stable(string $html): string
    {
        return (string) preg_replace('/name="_token" value="[^"]*"/', '', $html);
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
