<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\FingerprintsRows;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A mission of the common library (step 12.4), asked of the server and not of the buttons drawn: prof.durand reads every
 * tab of it with its answer key, gives it to his class and duplicates it - the copy is his, answer key included -; each
 * post that would change the original is a 404, prof.martin's the administrator included, and leaves every row as it was;
 * the administrator alone takes away one that is given to nobody. Lucas, a student, reads nothing of it.
 */
final class CommonMissionTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use FingerprintsRows;
    use SignsIn;

    private const string LIBRARY = '/teacher/library/missions';

    private KernelBrowser $client;
    private int $mission;
    private int $schoolClass;

    public function testEveryTeacherReadsGivesAndDuplicatesItAndNobodyChangesIt(): void
    {
        $this->prepare();
        $page = self::LIBRARY.'/'.$this->mission;
        foreach (['prof.durand', 'prof.martin'] as $login) {
            $this->submitLogin($this->client, $login);
            $library = $this->client->request('GET', self::LIBRARY)->filter('main');
            self::assertStringContainsString('Bibliothèque commune', $library->text());
            self::assertStringContainsString('Mars livré', $library->text());
            foreach (['', '/tasks', '/documents', '/answer-key', '/referential', '/settings', '/einvoicing', '/assignments'] as $tab) {
                $crawler = $this->client->request('GET', $page.$tab);
                self::assertResponseIsSuccessful($tab);
                self::assertStringContainsString('livrée avec Peyra', $crawler->filter('main')->text(), $tab);
            }
            $token = (string) $crawler->filter('#mission-duplicate input[name="_token"]')->attr('value');
            $before = $this->rows();
            foreach (['', '/tasks', '/documents', '/answer-key', '/answer-key/play', '/answer-key/record', '/answer-key/review', '/answer-key/import-sage', '/referential', '/settings', '/einvoicing', '/sage', '/sage/reimport'] as $tab) {
                $this->client->request('POST', $page.$tab, ['_token' => $token, 'title' => 'Abîmée', 'statement' => 'Abîmé']);
                self::assertResponseStatusCodeSame(404, $login.' '.$tab);
            }
            self::assertSame([], $this->changedSince($before));
            // The answer key's own dossier is opened by nobody, not even read.
            $this->client->request('GET', '/d/'.$this->answerKeyDossier($this->mission));
            self::assertResponseStatusCodeSame(404);
            $this->signOut($this->client);
        }

        $this->submitLogin($this->client, 'prof.durand');
        $token = (string) $this->client->request('GET', $page)->filter('#mission-duplicate input[name="_token"]')->attr('value');
        $before = $this->rows();
        $this->client->request('POST', $page.'/duplicate', ['_token' => $token]);
        self::assertResponseStatusCodeSame(303);
        $copy = self::getContainer()->get(MissionRepository::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(Mission::class, $copy);
        self::assertSame(['prof.durand', false, null], [$copy->getAuthor()?->getLogin(), $copy->isCommon(), $copy->getDeliveredAs()]);
        self::assertSame([], $this->changedSince($before));
        $entries = static fn (int $id): ?array => self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $id])?->getEntries();
        self::assertSame($entries($this->mission), $entries((int) $copy->getId()));
        self::assertCount(1, $entries($this->mission) ?? []);
        self::assertNotSame($this->answerKeyDossier($this->mission), $this->answerKeyDossier((int) $copy->getId()));
        $crawler = $this->client->request('GET', self::LIBRARY.'/'.$copy->getId());
        self::assertStringNotContainsString('livrée avec Peyra', $crawler->filter('main')->text());

        // Given to his own distribution; a colleague does not read it there.
        $this->client->request('POST', $page.'/assignments', ['_token' => $token, 'distribution' => (string) $this->distribution(), 'dueOn' => new \DateTimeImmutable('+7 days')->format('Y-m-d'), 'dueTime' => '18:00']);
        self::assertResponseRedirects($page.'/assignments');
        self::assertStringContainsString('BTS CG 1', $this->client->followRedirect()->filter('main table')->first()->text());
        $this->client->request('POST', $page.'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404, 'Un enseignant ne la retire pas.');
        $this->signOut($this->client);

        $this->submitLogin($this->client, 'lucas.bernard');
        foreach ([self::LIBRARY, $page, $page.'/answer-key', $page.'/assignments', '/d/'.$this->answerKeyDossier($this->mission)] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
        $this->client->request('POST', $page.'/duplicate', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnAdministratorTakesAwayOneGivenToNobody(): void
    {
        $this->prepare();
        $page = self::LIBRARY.'/'.$this->mission;
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $distribution = $this->distribution();
        $entityManager->clear();
        $assignment = new MissionAssignment($entityManager->find(Mission::class, $this->mission) ?? throw new \LogicException('Saved.'), $entityManager->find(Distribution::class, $distribution) ?? throw new \LogicException('Launched.'), $this->account($this->client, 'prof.durand') ?? throw new \LogicException('Signed in.'), new \DateTimeImmutable(), new \DateTimeImmutable('+7 days'));
        $entityManager->persist($assignment);
        $entityManager->flush();

        $this->submitLogin($this->client, 'prof.martin');
        $token = (string) $this->client->request('GET', $page)->filter('form[action$="/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $page.'/delete', ['_token' => $token]);
        self::assertStringContainsString('encore donnée à 1 distribution', $this->client->followRedirect()->text());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('DELETE FROM mission_assignment WHERE mission_id = ?', [$this->mission]);
        $entityManager->clear();
        $this->client->request('POST', $page.'/delete', ['_token' => $token]);
        self::assertResponseRedirects(self::LIBRARY);
        self::assertStringNotContainsString('Mars livré', $this->client->followRedirect()->filter('main table')->text(''));
        $this->client->request('GET', $page);
        self::assertResponseStatusCodeSame(404);
    }

    /** The class of prof.durand, Lucas in it, and « Mars livré » of the common library, its answer key recorded. */
    private function prepare(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->submitLogin($this->client, 'prof.martin');
        [, $cg1] = $this->buildYear($this->client, $this->account($this->client, 'prof.martin') ?? throw new \LogicException('Signed in.'), 2026, true);
        foreach (['lucas.bernard', 'prof.durand'] as $login) {
            $this->signOut($this->client);
            $this->submitLogin($this->client, $login);
        }
        $this->signOut($this->client);
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->schoolClass = (int) $cg1->getId();
        $entityManager->persist(new TeacherClass($this->durand(), $entityManager->find(SchoolClass::class, $this->schoolClass) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $template = $this->ledgerDossier();
        $now = new \DateTimeImmutable('2026-12-24');
        $mission = $container->get(MissionSheet::class)->create($template, 'Mars livré', 'test', $now);
        $container->get(DossierContext::class)->reset();
        $copy = $container->get(AnswerKeys::class)->play($mission, 'test', $now);
        $container->get(DossierContext::class)->within($copy, fn () => $this->entry($copy, 'ACH', '2026-03-20', 'FA-1', ['601000 D 100', '445660 D 20', '401000/F0001 C 120']));
        $container->get(AnswerKeys::class)->record($mission, 'test', $now);
        $mission->deliverAs('test:mars');
        $entityManager->flush();
        $this->mission = (int) $mission->getId();
    }

    private function distribution(): int
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $template = $entityManager->find(Mission::class, $this->mission)?->getTemplate() ?? throw new \LogicException('Saved.');
        $class = $entityManager->find(SchoolClass::class, $this->schoolClass) ?? throw new \LogicException('Built.');

        return (int) $container->get(Distributions::class)->launch($container->get(DistributionPlanner::class)->plan($template, $class, DistributionChoices::first()), $this->durand(), new \DateTimeImmutable())->getId();
    }

    private function answerKeyDossier(int $mission): int
    {
        return (int) self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission])?->getDossier()?->getId();
    }

    private function durand(): User
    {
        return $this->account($this->client, 'prof.durand') ?? throw new \LogicException('Signed in.');
    }
}
