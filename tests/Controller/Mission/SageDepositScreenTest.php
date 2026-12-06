<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTool;
use App\Enum\Mission\SageDepositState;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Sage\SageDepositRunner;
use App\Service\Mission\Sage\SageDeposits;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\RouterInterface;

/**
 * « Déposer mon export Sage » on the demonstration (lot 8, step 8.4): Inès's copy plays « Avril sur
 * Sage », prof.durand's mission given to her class. The form and its refusals (422, nothing
 * recorded), the accepted export made after the answer and reported, the deposit dossier read in
 * its ribbon and never edited, the deadline, and who reads: another student, a mission played in
 * Peyra and a refused account get 404 or the sign-in page.
 */
final class SageDepositScreenTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;

    public function testAStudentDepositsHerExportAndReadsItsReport(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy] = $this->world($client, true);
        $id = (int) $copy->getId();

        $crawler = $client->request('GET', '/d/'.$id.'/mission/sage');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Déposer mon export Sage');
        self::assertSelectorExists('input[type=file][name=file]');
        self::assertStringContainsString('Aucun export déposé', $crawler->filter('main')->text());

        $client->request('GET', '/d/'.$id.'/company');
        self::assertStringContainsString('Déposer mon export Sage', $client->getCrawler()->filter('#mission-panel')->text());

        $this->post($client, $id, 'avril.txt', 'sage100-vasseur-avril-erreurs.txt');
        self::assertResponseStatusCodeSame(303);
        $deposit = $this->deposits($client)[0];
        // The deposit was made once the answer left (kernel.terminate).
        self::assertSame(SageDepositState::Ready, $deposit->getState());
        self::assertResponseRedirects('/d/'.$id.'/mission/sage/'.$deposit->getId());

        $crawler = $client->request('GET', '/d/'.$id.'/mission/sage/'.$deposit->getId());
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('Le dépôt est prêt', $text);
        self::assertStringContainsString('DEL-2026-0016', $text, 'The set aside entry and its piece.');
        self::assertStringContainsString('Scierie Haut Forez', $text, 'The code created in the deposit.');
        self::assertStringContainsString('Déjà dans le dossier de départ', $text);

        $made = (int) $deposit->getDossier()?->getId();
        $crawler = $client->request('GET', '/d/'.$made);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('lecture seule', $crawler->filter('.px-contextbar')->text());

        $entry = $client->getContainer()->get(DossierContext::class)->within($deposit->getDossier() ?? throw new \LogicException(), fn (): ?int => $client->getContainer()->get(EntityManagerInterface::class)->getRepository(Entry::class)->findOneBy([])?->getId());
        self::assertNotNull($entry);
        $client->request('POST', '/d/'.$made.'/accounting/entries/'.$entry.'/delete', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        // Nobody writes into a deposit (lot 8): every route of a dossier but a reading answers 404 on it.
        $written = [];
        foreach ($client->getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            if (!str_starts_with($route->getPath(), '/d/{dossier}')) {
                continue;
            }
            foreach (array_diff($route->getMethods() ?: ['POST'], ['GET', 'HEAD']) as $method) {
                $path = (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => 'dossier' === $match[1] ? (string) $made : ('date' === $match[1] ? '2026-04-30' : (string) $entry), $route->getPath());
                $client->request($method, $path, ['_token' => 'x']);
                if (404 !== $client->getResponse()->getStatusCode()) {
                    $written[] = $method.' '.$name.': '.$client->getResponse()->getStatusCode();
                }
            }
        }
        self::assertSame([], $written, 'A route writes into a Sage deposit.');

        $client->request('GET', '/d/'.$id.'/company');
        self::assertStringContainsString('export Sage déposé le', $client->getCrawler()->filter('.px-mission')->text());
        $client->request('POST', '/d/'.$id.'/mission/submit', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404, 'A Sage mission has no « Rendre la mission ».');
    }

    public function testEveryRefusalComesBackUnderTheFieldAndRecordsNothing(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy] = $this->world($client, true);
        $id = (int) $copy->getId();

        foreach ([
            ['balance.csv', 'sage100-vasseur-balance-avril.csv', 'ressemble à une balance'],
            ['2025.txt', 'sage100-vasseur-exercice-2025.txt', 'Les écritures de ce fichier vont du 01/01/2025'],
            ['export.pdf', 'sage100-vasseur-avril-juste.txt', 'pdf'],
        ] as [$name, $fixture, $sentence]) {
            $crawler = $this->post($client, $id, $name, $fixture);
            self::assertResponseStatusCodeSame(422, $name);
            self::assertStringContainsString($sentence, $crawler->filter('.px-field__error')->text(), $name);
        }
        $crawler = $client->request('POST', '/d/'.$id.'/mission/sage', ['_token' => $client->getCrawler()->filter('input[name=_token]')->attr('value')]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choisissez le fichier', $crawler->filter('.px-field__error')->text());
        self::assertSame([], $this->deposits($client));
    }

    public function testTheDeadlineClosesTheDepositOnceSomethingIsDeposited(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy, $assignment] = $this->world($client, true);
        $id = (int) $copy->getId();
        $token = (string) $client->request('GET', '/d/'.$id.'/mission/sage')->filter('input[name=_token]')->attr('value');
        $client->getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE mission_assignment SET due_at = ? WHERE id = ?', ['2026-12-01 18:00:00', $assignment->getId()]);

        // Nothing deposited yet: one more is allowed, late.
        $this->post($client, $id, 'tard.txt', 'sage100-vasseur-avril-juste.txt');
        self::assertResponseStatusCodeSame(303);
        $deposit = $this->deposits($client)[0];
        self::assertTrue($deposit->isLate());
        $crawler = $client->request('GET', '/d/'.$id.'/mission/sage/'.$deposit->getId());
        self::assertStringContainsString('en retard', $crawler->filter('main')->text());

        // Then the door is closed: no field, and a post is a 404.
        $crawler = $client->request('GET', '/d/'.$id.'/mission/sage');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[type=file]');
        self::assertStringContainsString('tard.txt', $crawler->filter('main')->text());
        $this->post($client, $id, 'encore.txt', 'sage100-vasseur-avril-juste.txt', $token);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $this->deposits($client));
    }

    public function testADepositThatFailedIsRelaunchedFromItsPage(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy, $assignment] = $this->world($client, true);
        $id = (int) $copy->getId();
        $container = $client->getContainer();
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);
        $deposit = $container->get(SageDeposits::class)->receive($assignment, $copy, (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/Sage/sage100-vasseur-avril-juste.txt'), 'avril.txt', $ines, new \DateTimeImmutable());
        self::assertInstanceOf(SageDeposit::class, $deposit);
        // The copy's exercise closed between the deposit and its making: the pass fails.
        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('UPDATE exercise SET closed = 1 WHERE dossier_id = ?', [$id]);
        $container->get(SageDepositRunner::class)->make((int) $deposit->getId(), new \DateTimeImmutable());
        $connection->executeStatement('UPDATE exercise SET closed = 0 WHERE dossier_id = ? AND code = ?', [$id, '2026']);

        $crawler = $client->request('GET', '/d/'.$id.'/mission/sage/'.$deposit->getId());
        self::assertStringContainsString('n’a pas pu être fabriqué', $crawler->filter('main')->text());
        $form = $crawler->filter('form[action$="/retry"]');
        self::assertCount(1, $form);
        // A failed deposit took no entry: it shows no figure claiming a result.
        self::assertCount(0, $crawler->filter('.px-kpis'));
        $client->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name=_token]')->attr('value')]);
        self::assertResponseRedirects('/d/'.$id.'/mission/sage/'.$deposit->getId());
        // Made once the answer left (kernel.terminate).
        self::assertSame(SageDepositState::Ready, $this->deposits($client)[0]->getState());

        // A deposit that did not fail is not relaunched.
        $client->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name=_token]')->attr('value')]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMissionPlayedInPeyraHasNoDeposit(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy] = $this->world($client, false);

        $client->request('GET', '/d/'.$copy->getId().'/mission/sage');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWhoReadsTheDepositScreens(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy] = $this->world($client, true);
        $id = (int) $copy->getId();
        $this->post($client, $id, 'avril.txt', 'sage100-vasseur-avril-juste.txt');
        $deposit = $this->deposits($client)[0];
        $made = (int) $deposit->getDossier()?->getId();

        $expected = [
            'lucas.bernard' => [404, 404, 404],
            'prof.durand' => [200, 200, 200],
            'prof.martin' => [404, 404, 404],
            'enzo.petit' => [302, 302, 302],
        ];
        foreach ($expected as $login => $statuses) {
            self::ensureKernelShutdown();
            $other = static::createClient();
            $this->submitLogin($other, $login);
            $actual = [];
            foreach (['/d/'.$id.'/mission/sage', '/d/'.$id.'/mission/sage/'.$deposit->getId(), '/d/'.$made] as $url) {
                $other->request('GET', $url);
                $actual[] = $other->getResponse()->getStatusCode();
            }
            self::assertSame($statuses, $actual, $login);
        }
    }

    /**
     * The correction of a copy played on Sage (step 8.7): the teacher reads it in the deposit - only
     * the entries compared, the entry set aside beside the missing one -, publishes, and Inès reads
     * what her deposit set aside; Lucas, not hers, gets a 404.
     */
    public function testTheTeacherCorrectsTheDepositAndTheStudentReadsWhatWasSetAside(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$copy, $assignment] = $this->world($client, true);
        $id = (int) $copy->getId();
        $container = $client->getContainer();
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);
        $answerKeys = $container->get(AnswerKeys::class);
        $key = $answerKeys->play($assignment->getMission(), $durand, new \DateTimeImmutable());
        $container->get(DossierContext::class)->within($key, function () use ($key): void {
            foreach ([
                ['F26-0118', '2026-04-01', ['601400 D 628', '445660 D 125.60', '401000/F0002 C 753.60']],
                ['DEL-2026-0016', '2026-04-08', ['622600 D 2400', '445660 D 480', '401000/F0013 C 2880']],
            ] as [$piece, $day, $lines]) {
                $this->entry($key, 'ACH', $day, $piece, $lines);
            }
        });
        $answerKeys->record($assignment->getMission(), $durand, new \DateTimeImmutable());
        $this->post($client, $id, 'avril.txt', 'sage100-vasseur-avril-erreurs.txt');
        self::assertResponseStatusCodeSame(303);

        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mission réalisée sur Sage : seules les écritures sont comparées', $crawler->filter('main')->text());
        $token = (string) $crawler->filter('form input[name=_token]')->attr('value');
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction/'.$id);
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('Lu dans le dépôt Sage du', $text);
        self::assertStringContainsString('Écartée du dépôt Sage : L’écriture n’est pas équilibrée', $text);
        self::assertStringContainsString('Ouvrir le dépôt', $text);
        self::assertStringContainsString('Scierie Haut Forez', $text, 'the code created in the deposit');
        $client->request('POST', '/teacher/missions/'.$assignment->getId().'/correction/publish', ['_token' => $token]);
        self::assertResponseStatusCodeSame(303);

        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $crawler = $client->request('GET', '/d/'.$id.'/mission/'.$assignment->getId().'/correction');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('Écartées de votre dépôt', $text);
        self::assertStringContainsString('DEL-2026-0016', $text);
        self::assertStringContainsString('compte 607000 au lieu de 601400', $text);

        $this->signOut($client);
        $this->submitLogin($client, 'lucas.bernard');
        $client->request('GET', '/d/'.$id.'/mission/'.$assignment->getId().'/correction');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * « Importer le corrigé depuis Sage » (step 8.8): offered once the key is played, a refusal comes
     * back under the field (422), the right export is read and the key recorded; an author only,
     * and a mission played in Peyra has no such door.
     */
    public function testTheTeacherImportsTheAnswerKeyFromSage(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [, $assignment] = $this->world($client, true);
        $mission = $assignment->getMission();
        $base = '/teacher/library/missions/'.$mission->getId().'/answer-key';
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');

        $crawler = $client->request('GET', $base);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#sage-answer-key-form');
        $token = (string) $crawler->filter('form[action$="/play"] input[name="_token"]')->attr('value');
        $client->request('POST', $base.'/play', ['_token' => $token]);
        self::assertResponseStatusCodeSame(303);

        $crawler = $client->request('GET', $base);
        self::assertSelectorExists('#sage-answer-key-form input[type=file]');
        $upload = static function (string $name, string $fixture): array {
            $path = tempnam(sys_get_temp_dir(), 'sage');
            \assert(\is_string($path));
            copy(\dirname(__DIR__, 2).'/Fixtures/Sage/'.$fixture, $path);

            return ['file' => new UploadedFile($path, $name, null, null, true)];
        };
        $crawler = $client->request('POST', $base.'/import-sage', ['_token' => $token], $upload('balance.csv', 'sage100-vasseur-balance-avril.csv'));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('ressemble à une balance', $crawler->filter('.px-field__error')->text());

        $client->request('POST', $base.'/import-sage', ['_token' => $token], $upload('juste.txt', 'sage100-vasseur-avril-juste.txt'));
        self::assertResponseRedirects($base, 303);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('5 écritures ajoutées', $crawler->filter('body')->text());

        $client->request('POST', $base.'/import-sage', ['_token' => $token], $upload('encore.txt', 'sage100-vasseur-avril-juste.txt'));
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', $base.'/record', ['_token' => $token]);
        $crawler = $client->request('GET', $base);
        self::assertStringContainsString('FA-2604-0131', $crawler->filter('main')->text());

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $client->request('POST', $base.'/import-sage', ['_token' => $token], $upload('juste.txt', 'sage100-vasseur-avril-juste.txt'));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Inès's copy (and Lucas's, who is not hers), the template of the demonstration, « Avril sur Sage »
     * - or « Avril » played in Peyra - given to her class; the client is signed in as Inès.
     *
     * @return array{Dossier, MissionAssignment}
     */
    private function world(KernelBrowser $client, bool $onSage): array
    {
        $container = $client->getContainer();
        foreach (['prof.durand', 'lucas.bernard', 'ines.morel'] as $login) {
            $this->submitLogin($client, $login);
            $this->signOut($client);
        }
        $this->submitLogin($client, 'ines.morel');
        $entityManager = $container->get(EntityManagerInterface::class);
        $durand = $this->account($client, 'prof.durand');
        $ines = $this->account($client, 'ines.morel');
        \assert($durand instanceof User && $ines instanceof User);

        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $installer = $container->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $year = new SchoolYear(new \DateTimeImmutable('2041-09-01'), new \DateTimeImmutable('2042-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 Sage écrans', ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $distribution = new Distribution($template, $durand, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $copy = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $ines, $year, $at, $durand);
        $copy->comesFrom($template, $durand);
        $entityManager->persist($copy);
        $entityManager->flush();
        $container->get(DossierCopier::class)->copy($template, $copy, CopyKind::Template);
        $line = DistributionCopy::forStudent($distribution, $ines);
        $line->markReady($copy, $at);
        $entityManager->persist($line);
        $entityManager->flush();

        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Avril sur Sage', $durand, $at);
        $sheet->describe($mission, 'Avril sur Sage', 'Les factures d’avril, saisies dans Sage.', [MissionModule::Documents->value, MissionModule::Accounting->value], $durand, $onSage ? MissionTool::Sage : MissionTool::Peyra);
        $now = new \DateTimeImmutable();
        $assignment = $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now);

        return [$copy, $assignment];
    }

    private function post(KernelBrowser $client, int $id, string $name, string $fixture, ?string $token = null): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $client->request('GET', '/d/'.$id.'/mission/sage');
        $token ??= (string) $crawler->filter('input[name=_token]')->attr('value');
        $path = tempnam(sys_get_temp_dir(), 'sage');
        \assert(\is_string($path));
        copy(\dirname(__DIR__, 2).'/Fixtures/Sage/'.$fixture, $path);

        return $client->request('POST', '/d/'.$id.'/mission/sage', ['_token' => $token], ['file' => new UploadedFile($path, $name, null, null, true)]);
    }

    /** @return list<SageDeposit> */
    private function deposits(KernelBrowser $client): array
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->getRepository(SageDeposit::class)->findBy([], ['id' => 'ASC']);
    }
}
