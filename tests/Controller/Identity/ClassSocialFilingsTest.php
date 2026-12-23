<?php

declare(strict_types=1);

namespace App\Tests\Controller\Identity;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierMember;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Dossier\ClassDossiers;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Filing\ClassSocialFilings;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use App\Tests\Support\SocialFilingFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Classe › Déclarations, its social card (lot 13, step 13.5): Inès's dossier with the DSN of March replaced, a leave
 * reported and a rejection left, the one she shares with Lucas with a DSN after its due date, Lucas's own without any.
 */
final class ClassSocialFilingsTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;
    use SocialFilingFixtures;

    public function testEachDossierSaysWhatItFiledAndOnlyToItsTeacher(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin') ?? throw new \LogicException('Signed in.');
        [, $class, $other] = $this->buildYear($client, $martin, 2026, true);
        $container = $client->getContainer();
        foreach ([$class, $other] as $taught) {
            $container->get(SchoolClasses::class)->addTeacher($taught, $martin, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        }
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->flush();
        $students = [];
        foreach (['lucas.bernard', 'ines.morel', 'camille.dufour'] as $login) {
            $this->signOut($client);
            $this->submitLogin($client, $login);
            $students[$login] = (int) $this->account($client, $login)?->getId();
        }
        $this->signOut($client);
        $entityManager->clear();
        $year = $container->get(SchoolYearRepository::class)->findCurrent() ?? throw new \LogicException('Built.');
        [$lucas, $ines, $camille] = array_map(static fn (int $id): User => $entityManager->find(User::class, $id) ?? throw new \LogicException('Signed in.'), array_values($students));
        $own = $this->savedDossier(DossierKind::Student, $ines, $year, 'Menuiserie Inès');
        $without = $this->savedDossier(DossierKind::Student, $lucas, $year, 'Menuiserie Lucas');
        $shared = $this->savedDossier(DossierKind::Group, null, $year, 'Menuiserie partagée');
        $elsewhere = $this->savedDossier(DossierKind::Student, $camille, $year, 'Menuiserie Camille');
        foreach ([$ines, $lucas] as $student) {
            $entityManager->persist(new DossierMember($shared, $student, new \DateTimeImmutable('2026-11-27 10:00')));
        }
        $entityManager->flush();
        $page = '/teacher/classes/'.$class->getId().'/tax-filings';

        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', $page);
        self::assertSelectorTextContains('main', 'Aucun dossier de la classe n’a déposé de DSN.');

        $this->file($own, static fn (Dossier $own): array => [self::monthlyFiling($own, '2026-04-02'), self::monthlyFiling($own, '2026-04-10', 2, [], 'DSN-2026-000001'), self::leaveFiling($own), self::monthlyFiling($own, '2026-04-12', 3, [SocialAnomalyCode::NirMissing])]);
        $this->file($shared, static fn (Dossier $shared): array => [self::monthlyFiling($shared, '2026-04-20')]);
        $crawler = $client->request('GET', $page);
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('table:contains("Dernière DSN acceptée")')->filter('tbody tr');
        self::assertCount(2, $rows, 'Un dossier sans dépôt n’a pas de ligne.');
        $texts = $rows->each(static fn ($row): string => $row->text());
        sort($texts);
        $inOrder = implode("\n", $texts);
        self::assertStringContainsString('Morel Inès Menuiserie Inès SARL Mars 2026 le 10/04/2026 Arrêt de travail S001 DSN-2026-000003', $inOrder);
        self::assertStringContainsString('Bernard Lucas, Morel Inès Menuiserie partagée SARL Mars 2026 le 20/04/2026 Hors délai — —', $inOrder);
        self::assertStringNotContainsString('Menuiserie Lucas', $inOrder);
        self::assertCount(0, $rows->filter('a[href="/d/'.$own->getId().'/payroll/social-portal/filings/DSN-2026-000001"]'), 'Le dépôt remplacé ne vaut plus.');
        foreach (['DSN-2026-000002', 'DSN-2026-000009', 'DSN-2026-000003'] as $number) {
            self::assertCount(1, $rows->filter('a[href="/d/'.$own->getId().'/payroll/social-portal/filings/'.$number.'"]'), $number);
        }
        $client->request('GET', '/d/'.$own->getId().'/payroll/social-portal/filings/DSN-2026-000002');
        self::assertResponseIsSuccessful();

        // One query whatever the dossiers, the content of the filings never read.
        $all = $container->get(ClassDossiers::class)->rowsOf(array_map(static fn (Dossier $dossier): Dossier => $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('Saved.'), [$own, $shared, $without]));
        /** @var DebugDataHolder $holder */
        $holder = $container->get('doctrine.debug_data_holder');
        $counts = [];
        foreach ([\array_slice($all, 0, 1), $all] as $some) {
            $holder->reset();
            $container->get(ClassSocialFilings::class)->of($some);
            $queries = $holder->getData()['default'] ?? [];
            $counts[] = \count($queries);
            self::assertStringNotContainsString('content', implode(' ', array_column($queries, 'sql')));
        }
        self::assertSame([1, 1], $counts);

        // As the two other cards: a teacher opens any class of the field, and reads there the dossiers of the students they teach only
        // - prof.durand, those of « BTS CG 1 ».
        $this->file($elsewhere, static fn (Dossier $elsewhere): array => [self::monthlyFiling($elsewhere, '2026-04-02')]);
        $client->request('GET', '/teacher/classes/'.$other->getId().'/tax-filings');
        self::assertSelectorTextContains('main', 'Menuiserie Camille SARL Mars 2026 le 02/04/2026', 'prof.martin enseigne aux deux.');
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $container->get(SchoolClasses::class)->addTeacher($entityManager->find(SchoolClass::class, $class->getId()) ?? throw new \LogicException('Built.'), $durand, $durand, new \DateTimeImmutable('2026-11-27 10:00'));
        $entityManager->flush();
        self::assertCount(2, $client->request('GET', $page)->filter('table:contains("Dernière DSN acceptée") tbody tr'));
        $client->request('GET', '/teacher/classes/'.$other->getId().'/tax-filings');
        self::assertSelectorTextContains('main', 'Aucun dossier de la classe n’a déposé de DSN.');
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $client->request('GET', $page);
        self::assertResponseStatusCodeSame(404);
    }

    /** @param \Closure(Dossier): list<SocialFiling> $filings */
    private function file(Dossier $dossier, \Closure $filings): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $dossier = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('Saved.');
        static::getContainer()->get(DossierContext::class)->within($dossier, static function () use ($entityManager, $dossier, $filings): void {
            array_map($entityManager->persist(...), $filings($dossier));
            $entityManager->flush();
        });
    }
}
