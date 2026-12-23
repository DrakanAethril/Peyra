<?php

declare(strict_types=1);

namespace App\Tests\Controller\SqlLab;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Enum\Mission\MissionTaskCheck;
use App\EventListener\ContentSecurityPolicyListener;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionDetections;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * The Requêteur SQL in a mission (step 5.6, conception § 7): prof.durand gives a mission whose task
 * asks for the dossier's third parties sorted by code, and joins his reference query to it in the
 * answer key's copy. Lucas saves the right result with his query, Manon a result one row short; the
 * server never runs their queries - it runs the reference on each dossier's base and compares the
 * results. The task ticks itself once a query is joined; the student's page never carries the
 * reference; the base downloads as a SQLite file; a save without the page's token, or joined to a
 * task that asks for no query, is refused.
 */
final class SqlLabTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    private const string REFERENCE = "SELECT code, nom\nFROM tiers\nORDER BY code";

    public function testAMissionsQueriesAreCorrectedByTheirResults(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $students = [];
        foreach (['lucas.bernard', 'manon.chevalier'] as $login) {
            $this->submitLogin($client, $login);
            $students[] = (int) $this->account($client, $login)?->getId();
            $this->signOut($client);
        }
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TeacherClass($durand, $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $entityManager->flush();
        $template = $this->ledgerDossier();
        $client->getContainer()->get(DossierContext::class)->reset();
        $base = '/teacher/library/'.$template->getId().'/distribute';
        $crawler = $client->request('GET', $base.'/summary?'.http_build_query(['class' => $cg1->getId(), 'step' => 1, 'pick' => $students, 'mode' => 'individual']));
        $token = (string) $crawler->filter('form[action="'.$base.'"] input[name="_token"]')->attr('value');
        $launch = (string) $crawler->filter('form[action="'.$base.'"] input[name="launch"]')->attr('value');
        $client->request('POST', $base, ['_token' => $token, 'launch' => $launch, 'class' => $cg1->getId(), 'pick' => $students, 'mode' => 'individual']);
        self::assertResponseStatusCodeSame(303);

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $durand = $entityManager->find(User::class, $durand->getId()) ?? throw new \LogicException('Signed in.');
        $template = $entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('Saved.');
        $distribution = $container->get(DistributionRepository::class)->findOneBy([], ['id' => 'DESC']) ?? throw new \LogicException('Distributed.');
        $dossiers = [];
        foreach ($container->get(DistributionCopyRepository::class)->findByDistribution($distribution) as $copy) {
            $dossiers[$copy->getStudent()?->getLogin() ?? ''] = $copy->getDossier() ?? throw new \LogicException('Copied.');
        }
        $now = new \DateTimeImmutable();
        $mission = $container->get(MissionSheet::class)->create($template, 'Requêtes', $durand, $now);
        $mission->setTasks([['title' => 'Les tiers', 'instruction' => 'Listez les tiers par code.', 'check' => MissionTaskCheck::Query->value]]);
        $entityManager->flush();
        $task = $mission->getTasks()[0]['key'];
        $answerKeys = $container->get(AnswerKeys::class);
        $answerKeyCopy = $answerKeys->play($mission, $durand, $now);
        $context->within($answerKeyCopy, function () use ($container, $answerKeyCopy, $task, $durand): void {
            $path = $container->get(SqlDatabaseFile::class)->write($answerKeyCopy);
            $result = SqlDatabaseFile::run($path, self::REFERENCE);
            unlink($path);
            $saved = $container->get(SqlQueries::class)->save($answerKeyCopy, null, 'Référence', self::REFERENCE, $result->toArray(), $task, $durand);
            self::assertSame([], $saved['errors']);
        });
        $answerKeys->record($mission, $durand, $now);
        $given = (int) $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now)->getId();
        $context->reset();
        $this->signOut($client);

        $lucas = $dossiers['lucas.bernard'];
        $manon = $dossiers['manon.chevalier'];
        $right = ['columns' => ['code', 'nom'], 'rows' => [['A0001', 'Vasseur, Bernard'], ['C0019', 'Girard, Jean et Anne'], ['F0001', 'Scierie du Haut-Forez']]];
        $this->submitLogin($client, 'lucas.bernard');
        $token = $this->pageToken($client, $lucas);
        self::assertSelectorTextContains('#sql-task', 'Tâche 1 · Les tiers');
        self::assertStringNotContainsString('ORDER BY code', (string) $client->getResponse()->getContent(), 'the reference never reaches a student');
        $this->save($client, $lucas, $token, ['title' => 'Mes tiers', 'sql' => 'select code AS c, nom from tiers order by 1', 'task' => $task, 'result' => $right]);
        self::assertResponseIsSuccessful();
        $this->save($client, $lucas, 'wrong', ['title' => 'x', 'sql' => 'select 1', 'task' => '', 'result' => ['columns' => ['1'], 'rows' => [['1']]]]);
        self::assertResponseStatusCodeSame(404, 'the page\'s token or nothing');
        $this->save($client, $lucas, $token, ['title' => 'x', 'sql' => 'select 1', 'task' => 'tdeadbeef', 'result' => ['columns' => ['1'], 'rows' => [['1']]]]);
        self::assertResponseStatusCodeSame(422);
        $client->request('GET', '/d/'.$lucas->getId().'/sql/database.sqlite');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith("SQLite format 3\0", (string) $client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'application/vnd.sqlite3');
        $this->signOut($client);

        $this->submitLogin($client, 'manon.chevalier');
        $token = $this->pageToken($client, $manon);
        $this->save($client, $manon, $token, ['title' => 'Tiers', 'sql' => "select code, nom from tiers where code <> 'F0001' order by code", 'task' => $task, 'result' => ['columns' => ['code', 'nom'], 'rows' => array_slice($right['rows'], 0, 2)]]);
        self::assertResponseIsSuccessful();
        $this->signOut($client);

        $context->within($lucas, static function () use ($container, $task, $lucas): void {
            self::assertCount(1, $container->get(SqlQueryRepository::class)->findAllJoined());
            self::assertTrue($container->get(MissionDetections::class)->of($lucas, [MissionTaskCheck::Query])['query:'.$task] ?? false, 'the task ticks itself');
        });
        $context->reset();

        $this->submitLogin($client, 'prof.durand');
        $correction = '/teacher/missions/'.$given.'/correction';
        $client->request('GET', $correction.'/'.$lucas->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Même résultat que la requête du corrigé.');
        self::assertSelectorTextContains('main', 'l’ordre compte');
        $client->request('GET', $correction.'/'.$manon->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '2 lignes au lieu de 3.');
    }

    /** sql.js is the application's own file, never a CDN's, and its WebAssembly is served with the type the browser compiles. */
    public function testTheEngineIsServedByTheApplicationWithItsType(): void
    {
        $client = static::createClient();
        $packages = $client->getContainer()->get('assets.packages');
        $client->request('GET', $packages->getUrl('sqljs/sql-wasm.wasm'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/wasm');
        self::assertStringStartsWith("\0asm", (string) $client->getInternalResponse()->getContent());
        $client->request('GET', $packages->getUrl('sqljs/sql-wasm.js'));
        self::assertResponseIsSuccessful();
        // The worker a query runs in, which the page ends when the query does not finish: a script of the origin, so
        // that the site's policy needs nothing more than « script-src 'self' » (no blob:, no worker-src).
        $worker = $packages->getUrl('sql_lab/worker.js');
        self::assertStringStartsWith('/', $worker);
        $client->request('GET', $worker);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('javascript', (string) $client->getResponse()->headers->get('Content-Type'));
        self::assertStringNotContainsString('blob:', (string) preg_replace('/img-src[^;]*;/', '', ContentSecurityPolicyListener::policy([], null)));
    }

    /**
     * « Tables affichées »: the tables hidden in the dossier's cookie arrive hidden in the schema beside
     * the editor and are left out of the diagram under it, which opens on a new query and arrives
     * folded on a saved one; « Schéma des données » keeps them all.
     */
    public function testHiddenTablesLeaveTheEditorsSchemaAndDiagram(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $dossier = $this->ledgerDossier();
        static::getContainer()->get(DossierContext::class)->leave();
        $base = '/d/'.$dossier->getId().'/sql';

        $crawler = $client->request('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertCount(13, $crawler->filter('.px-schema-frame svg a'));
        self::assertCount(0, $crawler->filter('.px-tree details[hidden]'));
        self::assertNull($crawler->filter('#sql-diagram-body')->attr('hidden'), 'Open on a new query.');

        $client->getCookieJar()->set(new Cookie('px_sql_hidden', 'salarie.bulletin.inconnue', path: $base));
        $crawler = $client->request('GET', $base);
        self::assertSame(['salarie', 'bulletin'], $crawler->filter('.px-tree details[hidden]')->each(static fn ($node): string => (string) $node->attr('data-table')));
        self::assertCount(11, $crawler->filter('.px-schema-frame svg a'));
        self::assertStringNotContainsString('>salarie<', (string) $crawler->filter('.px-schema-frame')->html());
        self::assertSame(['salarie', 'bulletin'], $crawler->filter('#sql-tables-diagram input:not([checked])')->each(static fn ($node): string => (string) $node->attr('value')));
        self::assertSelectorTextContains('[data-sql-lab-target="tablesMeta"]', '11 tables sur 13');

        $fragment = $client->request('GET', $base.'/diagram');
        self::assertResponseIsSuccessful();
        self::assertCount(11, $fragment->filter('svg a'));

        $crawler = $client->request('GET', $base.'/schema');
        self::assertCount(13, $crawler->filter('svg.px-schema-diagram a'));

        $this->save($client, $dossier, $this->pageToken($client, $dossier), ['title' => 'Tiers', 'sql' => 'select code from tiers', 'task' => '', 'result' => ['columns' => ['code'], 'rows' => [['A0001']]]]);
        self::assertResponseIsSuccessful();
        $saved = json_decode((string) $client->getInternalResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($saved) && \is_string($saved['url']));
        $crawler = $client->request('GET', $saved['url']);
        self::assertNotNull($crawler->filter('#sql-diagram-body')->attr('hidden'), 'A saved query runs at once: its result is in view.');
        self::assertSame('Déplier', trim($crawler->filter('.px-sql-fold')->text()));
    }

    private function pageToken(KernelBrowser $client, Dossier $dossier): string
    {
        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/sql');
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('[data-sql-lab-token-value]')->attr('data-sql-lab-token-value');
    }

    /** @param array<string, mixed> $body */
    private function save(KernelBrowser $client, Dossier $dossier, string $token, array $body): void
    {
        $client->request('POST', '/d/'.$dossier->getId().'/sql/save', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PEYRA_TOKEN' => $token], content: json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
