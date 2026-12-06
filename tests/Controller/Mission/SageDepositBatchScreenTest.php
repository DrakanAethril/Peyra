<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Entity\Mission\SageDepositBatch;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTool;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * « Déposer les exports Sage » (lot 8, step 8.6): three files sent at once - the right export named
 * after Inès, an unnamed one, a balance - read and proposed, then confirmed (the balance refused, the
 * unnamed one left without a student); a copy chosen twice blocks the confirmation; abandoning
 * deposits nothing; thirty-five files are taken in one request; and who may do it.
 */
final class SageDepositBatchScreenTest extends WebTestCase
{
    use SignsIn;

    public function testThreeFilesAreReadProposedAndConfirmed(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$assignment, $ines] = $this->world($client);
        $url = '/teacher/missions/'.$assignment->getId().'/sage-batch';

        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/follow');
        self::assertSelectorExists('a[href="'.$url.'"]');
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[type=file][multiple][name="files[]"]');

        $client->request('POST', $url, ['_token' => $this->token($crawler)], ['files' => [
            $this->file('ines.morel.txt', 'sage100-vasseur-avril-juste.txt'),
            $this->file('export-inconnu.txt', 'sage100-vasseur-avril-erreurs.txt'),
            $this->file('balance.csv', 'sage100-vasseur-balance-avril.csv'),
        ]]);
        $batch = $this->entityManager($client)->getRepository(SageDepositBatch::class)->findOneBy([]);
        self::assertNotNull($batch);
        self::assertResponseRedirects($url.'/'.$batch->getId());
        $crawler = $client->followRedirect();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('244 écritures', $text, 'The right export: the template’s 239 entries and April’s five.');
        self::assertStringContainsString('245 écritures', $text);
        self::assertStringContainsString('Refusé', $text);
        self::assertStringContainsString('balance ou à un grand livre', $text);
        self::assertSame((string) $ines->getId(), $crawler->filter('select[name="copy[0]"] option[selected]')->attr('value'), 'Guessed from the file name.');
        self::assertSame('', $crawler->filter('select[name="copy[1]"] option[selected]')->attr('value'), 'Nobody guessed for the unnamed one.');
        self::assertCount(0, $crawler->filter('select[name="copy[2]"]'), 'A refused file has no student.');

        $form = $crawler->filter('#sage-batch-confirm')->form();
        $client->submit($form);
        self::assertResponseRedirects('/teacher/missions/'.$assignment->getId().'/follow');
        $crawler = $client->followRedirect();
        $flash = $crawler->filter('.px-status, footer, body')->text();
        self::assertStringContainsString('1 export déposé', $flash);
        self::assertStringContainsString('1 refusé', $flash);
        self::assertStringContainsString('1 laissé sans étudiant (export-inconnu.txt)', $flash);

        $em = $this->entityManager($client);
        $em->clear();
        self::assertSame(0, $em->getRepository(SageDepositBatch::class)->count([]), 'The batch is gone once confirmed.');
        $deposits = $em->getRepository(SageDeposit::class)->findAll();
        self::assertCount(1, $deposits);
        self::assertSame($ines->getId(), $deposits[0]->getCopy()->getId());
        self::assertSame('ines.morel.txt', $deposits[0]->getFileName());
        $durand = $this->account($client, 'prof.durand');
        self::assertSame($durand->getId(), $deposits[0]->getDepositedBy()->getId(), 'Deposited in the teacher\'s name.');
    }

    public function testACopyChosenTwiceBlocksAndAbandoningDepositsNothing(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$assignment, $ines] = $this->world($client);
        $url = '/teacher/missions/'.$assignment->getId().'/sage-batch';
        $crawler = $client->request('GET', $url);
        $client->request('POST', $url, ['_token' => $this->token($crawler)], ['files' => [
            $this->file('ines.morel.txt', 'sage100-vasseur-avril-juste.txt'),
            $this->file('copie.txt', 'sage100-vasseur-avril-erreurs.txt'),
        ]]);
        $crawler = $client->followRedirect();

        $form = $crawler->filter('#sage-batch-confirm')->form();
        $field = $form['copy[1]'];
        \assert($field instanceof ChoiceFormField);
        $field->select((string) $ines->getId());
        $crawler = $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Déjà choisi pour un autre fichier', $crawler->filter('main')->text());
        self::assertSame(0, $this->entityManager($client)->getRepository(SageDeposit::class)->count([]));

        $client->submit($crawler->filter('#sage-batch-abandon')->form());
        self::assertResponseRedirects('/teacher/missions/'.$assignment->getId().'/follow');
        $em = $this->entityManager($client);
        self::assertSame(0, $em->getRepository(SageDepositBatch::class)->count([]));
        self::assertSame(0, $em->getRepository(SageDeposit::class)->count([]));
    }

    public function testANewBatchReplacesTheOneNotConfirmedAndNothingSentIsAnError(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$assignment] = $this->world($client);
        $url = '/teacher/missions/'.$assignment->getId().'/sage-batch';
        $crawler = $client->request('GET', $url);
        $token = $this->token($crawler);

        $client->request('POST', $url, ['_token' => $token]);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', $url, ['_token' => $token], ['files' => [$this->file('a.txt', 'sage100-vasseur-avril-juste.txt')]]);
        $client->request('POST', $url, ['_token' => $token], ['files' => [$this->file('b.txt', 'sage100-vasseur-avril-juste.txt'), $this->file('c.txt', 'sage100-vasseur-avril-juste.txt')]]);
        $batches = $this->entityManager($client)->getRepository(SageDepositBatch::class)->findAll();
        self::assertCount(1, $batches);
        self::assertCount(2, $batches[0]->getFiles());
        $crawler = $client->request('GET', $url);
        self::assertStringContainsString('Un lot de 2 fichiers attend', $crawler->filter('main')->text());
    }

    public function testThirtyFiveFilesAreTakenInOneRequest(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$assignment] = $this->world($client);
        $url = '/teacher/missions/'.$assignment->getId().'/sage-batch';
        $crawler = $client->request('GET', $url);
        $files = [];
        for ($i = 1; $i <= 35; ++$i) {
            $files[] = $this->file(\sprintf('export-%02d.txt', $i), 'sage100-vasseur-avril-juste.txt');
        }
        $client->request('POST', $url, ['_token' => $this->token($crawler)], ['files' => $files]);
        $batch = $this->entityManager($client)->getRepository(SageDepositBatch::class)->findOneBy([]);
        self::assertNotNull($batch);
        self::assertResponseRedirects($url.'/'.$batch->getId());
        self::assertCount(35, $batch->getFiles());
        $crawler = $client->followRedirect();
        self::assertCount(35, $crawler->filter('#sage-batch-confirm tbody tr'));
    }

    public function testWhoMayDepositForTheClass(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$assignment] = $this->world($client);
        $url = '/teacher/missions/'.$assignment->getId().'/sage-batch';

        foreach (['prof.martin' => 404, 'ines.morel' => 404, 'enzo.petit' => 302] as $login => $status) {
            self::ensureKernelShutdown();
            $other = static::createClient();
            $this->submitLogin($other, $login);
            $other->request('GET', $url);
            self::assertSame($status, $other->getResponse()->getStatusCode(), $login);
            $other->request('POST', $url.'/1/abandon', ['_token' => 'x']);
            self::assertContains($other->getResponse()->getStatusCode(), [404, 302], $login);
        }
    }

    private function file(string $name, string $fixture): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'sage');
        copy(\dirname(__DIR__, 2).'/Fixtures/Sage/'.$fixture, (string) $copy);

        return new UploadedFile((string) $copy, $name, null, null, true);
    }

    private function token(Crawler $crawler): string
    {
        return (string) $crawler->filter('input[name=_token]')->attr('value');
    }

    private function entityManager(KernelBrowser $client): EntityManagerInterface
    {
        return $client->getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * The template of the demonstration, « Avril sur Sage » given to a class of Inès and Lucas by
     * prof.durand, who signs in.
     *
     * @return array{MissionAssignment, Dossier}
     */
    private function world(KernelBrowser $client): array
    {
        $container = $client->getContainer();
        foreach (['ines.morel', 'lucas.bernard', 'prof.martin', 'prof.durand'] as $login) {
            $this->submitLogin($client, $login);
            $this->signOut($client);
        }
        $entityManager = $this->entityManager($client);
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);

        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $installer = $container->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $year = new SchoolYear(new \DateTimeImmutable('2045-09-01'), new \DateTimeImmutable('2046-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 Sage lot de classe', ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $distribution = new Distribution($template, $durand, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $ines = null;
        foreach (['ines.morel', 'lucas.bernard'] as $login) {
            $student = $this->account($client, $login);
            \assert($student instanceof User);
            $copy = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, $at, $durand);
            $copy->comesFrom($template, $durand);
            $entityManager->persist($copy);
            $entityManager->flush();
            $container->get(DossierCopier::class)->copy($template, $copy, CopyKind::Template);
            $line = DistributionCopy::forStudent($distribution, $student);
            $line->markReady($copy, $at);
            $entityManager->persist($line);
            $entityManager->flush();
            $ines ??= $copy;
        }

        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Avril sur Sage', $durand, $at);
        $sheet->describe($mission, 'Avril sur Sage', 'Les factures d’avril, saisies dans Sage.', [MissionModule::Documents->value, MissionModule::Accounting->value], $durand, MissionTool::Sage);
        $now = new \DateTimeImmutable();
        $assignment = $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now);
        $this->submitLogin($client, 'prof.durand');

        return [$assignment, $ines];
    }
}
