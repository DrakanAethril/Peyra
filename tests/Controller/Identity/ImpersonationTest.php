<?php

declare(strict_types=1);

namespace App\Tests\Controller\Identity;

use App\Entity\Identity\AdministrationEvent;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Enum\Identity\AdministrationAction;
use App\Repository\Identity\SchoolClassRepository;
use App\Repository\Identity\TeacherClassRepository;
use App\Service\Identity\Enrolments;
use App\Service\Identity\SchoolClasses;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The three asks of 2026-11-29: a teacher of the directory who has never signed in is named in a
 * class; a test class whose students are fictitious accounts Peyra creates; « Se connecter en tant
 * que », a teacher into a student of their classes, an administrator into a teacher or a student.
 */
final class ImpersonationTest extends WebTestCase
{
    use BuildsSchool;
    use SignsIn;

    public function testATeacherWhoNeverSignedInIsNamedInAClass(): void
    {
        [$client, $cg1] = $this->school();

        // The autocomplete offers prof.durand from the directory, never prof.leroy (refused by the entry rule).
        $client->request('GET', '/teacher/admin/classes/teachers/search?q=durand');
        self::assertSame([['id' => 'login:prof.durand', 'name' => 'Sophie Durand', 'login' => 'prof.durand · pas encore connecté']], $this->json($client));
        $client->request('GET', '/teacher/admin/classes/teachers/search?q=leroy');
        self::assertSame([], $this->json($client));

        $crawler = $client->request('GET', '/teacher/admin/classes/'.$cg1->getId());
        $form = $crawler->filter('form[action$="/teachers"]')->form();
        $form['teacher']->setValue('login:prof.durand');
        $client->submit($form);
        self::assertResponseRedirects('/teacher/admin/classes/'.$cg1->getId());
        $client->followRedirect();
        self::assertSelectorTextContains('.px-statusbar', 'Sophie Durand enseigne en BTS CG 1.');
        $durand = $this->account($client, 'prof.durand');
        self::assertNotNull($durand);
        self::assertNull($durand->getLastLoginAt());
        self::assertTrue($durand->isTeacher());
        self::assertNotNull($client->getContainer()->get(TeacherClassRepository::class)->findOneByTeacherAndClass($durand, $this->reload($client, $cg1)));

        // Her first sign-in finds that account and the class.
        $id = $durand->getId();
        $this->as($client, 'prof.durand');
        self::assertSame($id, $this->account($client, 'prof.durand')?->getId());
        $client->request('GET', '/teacher/classes/'.$cg1->getId());
        self::assertSelectorTextContains('.px-pagehead', 'Votre classe');
    }

    public function testATeacherEntersTheAccountOfAStudentOfTheirClassesOnly(): void
    {
        [$client, $cg1] = $this->school();
        foreach (['lucas.bernard', 'yasmine.haddad', 'prof.durand'] as $login) {
            $this->as($client, $login);
        }
        $this->teach($client, 'prof.durand', $cg1);
        $lucas = $this->account($client, 'lucas.bernard');
        $yasmine = $this->account($client, 'yasmine.haddad');
        \assert($lucas instanceof User && $yasmine instanceof User);

        // The picker offers Lucas (BTS CG 1), not Yasmine (BTS CG 2).
        $client->request('GET', '/teacher/impersonate/search?q=bernard');
        self::assertSame(['Bernard Lucas'], array_column($this->json($client), 'name'));
        $client->request('GET', '/teacher/impersonate/search?q=haddad');
        self::assertSame([], $this->json($client));

        // From Lucas's record: the banner, his space, and the journal.
        $crawler = $client->request('GET', '/teacher/students/'.$lucas->getId());
        $client->submit($crawler->filter('form[action="/teacher/impersonate"]')->form());
        $this->followAll($client);
        self::assertSelectorTextContains('.px-contextbar--impersonation', 'Vous êtes connecté en tant que Lucas Bernard');
        self::assertSelectorTextContains('.px-contextbar--impersonation', 'Revenir au compte de Sophie Durand');
        $client->request('GET', '/teacher');
        self::assertResponseStatusCodeSame(404);
        self::assertSame([['impersonation_started', 'prof.durand', 'lucas.bernard']], $this->journal($client));

        // Back to her own account.
        $client->request('GET', '/dossiers');
        $client->click($client->getCrawler()->filter('.px-contextbar--impersonation a')->link());
        $this->followAll($client);
        self::assertSelectorNotExists('.px-contextbar--impersonation');
        $client->request('GET', '/teacher');
        self::assertResponseIsSuccessful();
        self::assertSame(['impersonation_started', 'impersonation_ended'], array_column($this->journal($client), 0));

        // Yasmine is not hers: refused by the screen and by the firewall alike.
        $client->request('POST', '/teacher/impersonate', ['_token' => $this->token($client), 'user' => (string) $yasmine->getId()]);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/?_switch_user='.urlencode($yasmine->getUserIdentifier()));
        self::assertResponseStatusCodeSame(404);
        self::assertCount(2, $this->journal($client));
    }

    public function testAnAdministratorEntersATeacherButNoAdministrator(): void
    {
        [$client] = $this->school();
        $this->as($client, 'prof.durand');
        $this->as($client, 'prof.martin');
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);

        $client->request('GET', '/teacher/impersonate/search?q=prof');
        self::assertSame(['Durand Sophie'], array_column($this->json($client), 'name'));
        $client->request('POST', '/teacher/impersonate', ['_token' => $this->token($client), 'user' => (string) $durand->getId()]);
        $this->followAll($client);
        self::assertSelectorTextContains('.px-contextbar--impersonation', 'Vous êtes connecté en tant que Sophie Durand');
        $client->request('GET', '/teacher/admin/classes');
        self::assertResponseStatusCodeSame(404);
    }

    public function testATestClassHoldsFictitiousStudentsOnly(): void
    {
        [$client, $cg1] = $this->school();
        $crawler = $client->request('GET', '/teacher/admin/classes');
        $box = $crawler->filter('form[action="/teacher/admin/classes"]')->form(['name' => 'Classe d’essai', 'level' => '1']);
        $test = $box['test'];
        \assert($test instanceof ChoiceFormField);
        $test->tick();
        $client->submit($box);
        $client->followRedirect();
        $test = $client->getContainer()->get(SchoolClassRepository::class)->findOneBy(['name' => 'Classe d’essai']);
        \assert($test instanceof SchoolClass);
        self::assertTrue($test->isTest());

        // Three fictitious students, placed at once.
        $crawler = $client->request('GET', '/teacher/admin/classes/'.$test->getId());
        $client->submit($crawler->filter('form[action$="/test-students"]')->form(['count' => '3']));
        $client->followRedirect();
        self::assertSelectorTextContains('.px-statusbar', '3 étudiants fictifs créés en Classe d’essai.');
        $crawler = $client->request('GET', '/teacher/classes/'.$test->getId());
        self::assertSame(['Étudiant test 01', 'Étudiant test 02', 'Étudiant test 03'], $crawler->filter('tbody td:nth-child(2) a')->each(static fn ($a): string => $a->text()));
        self::assertSelectorNotExists('#add-student');
        $login = 'test-'.$test->getId().'-01';
        $fictitious = $this->account($client, $login);
        \assert($fictitious instanceof User);
        self::assertTrue($fictitious->isTestAccount());

        // Out of the rentrée: no next class, no mapping, nobody of the directory in it, never « à placer ».
        $refusal = $client->getContainer()->get(SchoolClasses::class)->nextClassRefusal($this->reload($client, $test), $this->reload($client, $cg1));
        self::assertSame('Une classe de test n’a pas de classe suivante.', $refusal);
        $crawler = $client->request('GET', '/teacher/admin/directory');
        self::assertCount(0, $crawler->filter('option:contains("Classe d’essai")'));
        $this->as($client, 'lucas.bernard');
        $this->as($client, 'prof.martin');
        $lucas = $this->account($client, 'lucas.bernard');
        \assert($lucas instanceof User);
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        $result = $client->getContainer()->get(Enrolments::class)->place([$lucas], $this->reload($client, $test), $martin, new \DateTimeImmutable('2026-11-29'));
        self::assertSame(0, $result->placed);
        $client->request('GET', '/teacher/classes/unplaced');
        self::assertSelectorTextNotContains('main', 'Étudiant test');

        // No sign-in reaches a fictitious account; « Se connecter en tant que » does.
        $this->signOut($client);
        $this->submitLogin($client, $login);
        self::assertSame('Identifiant ou mot de passe incorrect.', $this->loginError($client));
        $this->submitLogin($client, 'prof.martin');
        $client->request('POST', '/teacher/impersonate', ['_token' => $this->token($client), 'user' => (string) $fictitious->getId()]);
        $this->followAll($client);
        self::assertSelectorTextContains('.px-contextbar--impersonation', 'Vous êtes connecté en tant que Étudiant test 01');
        $client->request('GET', '/dossiers');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.px-pagehead', 'Classe d’essai');
    }

    /** @return array{KernelBrowser, SchoolClass} signed in as prof.martin, administrator, with a current year */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);

        return [$client, $cg1];
    }

    private function teach(KernelBrowser $client, string $login, SchoolClass $class): void
    {
        $teacher = $this->account($client, $login);
        \assert($teacher instanceof User);
        $client->getContainer()->get(SchoolClasses::class)->addTeacher($this->reload($client, $class), $teacher, $teacher, new \DateTimeImmutable('2026-11-29'));
    }

    private function as(KernelBrowser $client, string $login): void
    {
        $this->signOut($client);
        $this->submitLogin($client, $login);
    }

    private function followAll(KernelBrowser $client): void
    {
        while ($client->getResponse()->isRedirect()) {
            $client->followRedirect();
        }
    }

    /** The CSRF token of « Se connecter en tant que », read on its screen. */
    private function token(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/teacher/impersonate');

        return (string) $crawler->filter('form[action="/teacher/impersonate"] input[name="_token"]')->attr('value');
    }

    /** @return list<array<string, mixed>> */
    private function json(KernelBrowser $client): array
    {
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        /* @var list<array<string, mixed>> */
        return array_values($data);
    }

    /** @return list<array{string, string, string}> the impersonation lines: action, actor, subject */
    private function journal(KernelBrowser $client): array
    {
        $events = $client->getContainer()->get(EntityManagerInterface::class)->getRepository(AdministrationEvent::class)->findBy(['action' => [AdministrationAction::ImpersonationStarted, AdministrationAction::ImpersonationEnded]], ['id' => 'ASC']);

        return array_map(static fn (AdministrationEvent $e): array => [$e->getAction()->value, $e->getActor()->getLogin(), $e->getSubjectLogin()], $events);
    }

    private function reload(KernelBrowser $client, SchoolClass $class): SchoolClass
    {
        return $client->getContainer()->get(SchoolClassRepository::class)->find($class->getId()) ?? throw new \LogicException('No class.');
    }
}
