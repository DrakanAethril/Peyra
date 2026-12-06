<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Entity\Mission\SageMissionCorrespondence;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTool;
use App\Enum\Mission\SageDepositState;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Sage\SageDepositRunner;
use App\Service\Mission\Sage\SageDeposits;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Mission › Correspondances Sage and the deposit column of the follow-up (lot 8, step 8.5): the
 * erreurs export deposited for Inès, the codes the deposit met listed with what the rule proposes,
 * a correspondence imposed (and refused when the template does not hold it), the banner and
 * « Réimporter » that make the deposit again with it, who may read all that, and the follow-up
 * showing the deposit with « Déposer pour l'étudiant ».
 */
final class MissionSageScreenTest extends WebTestCase
{
    use SignsIn;

    public function testTheTabListsTheCodesMetAndTheTeacherImposesOne(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$mission, $assignment, $copy] = $this->world($client, true);
        $url = '/teacher/library/missions/'.$mission->getId().'/sage';

        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun code à rapprocher', $crawler->filter('main')->text());

        $deposit = $this->deposit($client, $assignment, $copy);
        $crawler = $client->request('GET', $url);
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('60700000', $text, 'The account of Sage.');
        self::assertStringContainsString('SCIEHF', $text);
        self::assertStringContainsString('créé dans le dépôt', $text);
        self::assertStringNotContainsString('autrement', $text, 'Nothing imposed yet.');
        self::assertSelectorExists('select[name="decision[third_party][SCIEHF]"]');
        self::assertSelectorExists('input[name="decision[account][60700000]"]');

        // A code the template does not hold: refused whole, under its row, nothing kept.
        $token = (string) $crawler->filter('input[name=_token]')->attr('value');
        $crawler = $client->request('POST', $url, ['_token' => $token, 'decision' => ['third_party' => ['SCIEHF' => 'ZZZ'], 'account' => ['60700000' => '999999']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(2, $crawler->filter('.px-field__error'));
        self::assertSame(0, $client->getContainer()->get(EntityManagerInterface::class)->getRepository(SageMissionCorrespondence::class)->count([]));

        // Imposed on a third party the template holds: remembered, and the banner offers « Réimporter ».
        $thirdParty = $crawler->filter('select[name="decision[third_party][SCIEHF]"] option')->reduce(static fn ($option): bool => '' !== $option->attr('value'))->first()->attr('value');
        $client->request('POST', $url, ['_token' => $token, 'decision' => ['third_party' => ['SCIEHF' => $thirdParty], 'account' => ['60700000' => '']]]);
        self::assertResponseRedirects($url);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('1 correspondance enregistrée', $crawler->text());
        self::assertStringContainsString('1 dépôt lirait autrement', $crawler->filter('main')->text());
        self::assertSame($thirdParty, $crawler->filter('select[name="decision[third_party][SCIEHF]"] option[selected]')->attr('value'));

        $client->submit($crawler->selectButton('Réimporter')->form());
        self::assertResponseRedirects($url);
        $crawler = $client->followRedirect();
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $again = $entityManager->getRepository(SageDeposit::class)->find($deposit->getId());
        self::assertSame(SageDepositState::Ready, $again->getState(), 'The deposit was made again after the answer.');
        self::assertSame([], $again->getReport()['created']['thirdParties'], 'SCIEHF is no longer created in the deposit.');
        self::assertStringNotContainsString('autrement', $crawler->filter('main')->text());

        // Given back to the rule: the deposit would read otherwise again.
        $client->request('POST', $url, ['_token' => $token, 'decision' => ['third_party' => ['SCIEHF' => '']]]);
        self::assertSame(0, $entityManager->getRepository(SageMissionCorrespondence::class)->count([]));
        $crawler = $client->request('GET', $url);
        self::assertStringContainsString('1 dépôt lirait autrement', $crawler->filter('main')->text());
    }

    public function testTheFollowUpShowsTheDepositAndOffersToDepositForTheStudent(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [, $assignment, $copy] = $this->world($client, true);

        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/follow');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun dépôt', $crawler->filter('main')->text());
        self::assertSelectorExists('a[href="/d/'.$copy->getId().'/mission/sage"]');
        // The deposit link sits in the Sage column, not in the actions: the row must fit at 1440 px.
        self::assertCount(1, $crawler->filter('td a[href="/d/'.$copy->getId().'/mission/sage"]'));
        self::assertCount(0, $crawler->filter('td.px-u-right a[href="/d/'.$copy->getId().'/mission/sage"]'));

        $this->deposit($client, $assignment, $copy);
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/follow');
        self::assertStringContainsString('Prêt', $crawler->filter('main')->text());
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Prêt', $crawler->filter('main')->text());
        self::assertSelectorExists('a[href="/d/'.$copy->getId().'/mission/sage"]');
    }

    public function testAMissionPlayedInPeyraHasNoSageTab(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$mission, $assignment] = $this->world($client, false);

        $client->request('GET', '/teacher/library/missions/'.$mission->getId().'/sage');
        self::assertResponseStatusCodeSame(404);
        $crawler = $client->request('GET', '/teacher/library/missions/'.$mission->getId());
        self::assertStringNotContainsString('Correspondances Sage', $crawler->filter('main')->text());
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/follow');
        self::assertStringNotContainsString('Dépôt Sage', $crawler->filter('main')->text());
    }

    public function testWhoReadsTheTab(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        [$mission] = $this->world($client, true);
        $id = (int) $mission->getId();

        foreach (['prof.durand' => 200, 'prof.martin' => 404, 'lucas.bernard' => 404, 'enzo.petit' => 302] as $login => $status) {
            self::ensureKernelShutdown();
            $other = static::createClient();
            $this->submitLogin($other, $login);
            $other->request('GET', '/teacher/library/missions/'.$id.'/sage');
            self::assertSame($status, $other->getResponse()->getStatusCode(), $login);
            $other->request('POST', '/teacher/library/missions/'.$id.'/sage/reimport', ['_token' => 'x']);
            self::assertContains($other->getResponse()->getStatusCode(), [404, 302], $login);
        }
    }

    /** The erreurs export deposited for Inès's copy and made. */
    private function deposit(KernelBrowser $client, MissionAssignment $assignment, Dossier $copy): SageDeposit
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        // The requests made since the world was built left these entities detached.
        $assignment = $entityManager->find(MissionAssignment::class, $assignment->getId()) ?? throw new \LogicException('The assignment exists.');
        $copy = $entityManager->find(Dossier::class, $copy->getId()) ?? throw new \LogicException('The copy exists.');
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);
        $now = new \DateTimeImmutable('2026-12-06 10:00');
        $deposit = $container->get(SageDeposits::class)->receive($assignment, $copy, (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/Sage/sage100-vasseur-avril-erreurs.txt'), 'hugo.txt', $ines, $now);
        \assert($deposit instanceof SageDeposit);
        self::assertTrue($container->get(SageDepositRunner::class)->make((int) $deposit->getId(), $now));
        $entityManager->clear();

        return $entityManager->find(SageDeposit::class, $deposit->getId()) ?? throw new \LogicException('The deposit is recorded.');
    }

    /**
     * Inès's copy, the template of the demonstration, « Avril sur Sage » (or played in Peyra) given to
     * her class by prof.durand, who signs in.
     *
     * @return array{Mission, MissionAssignment, Dossier}
     */
    private function world(KernelBrowser $client, bool $onSage): array
    {
        $container = $client->getContainer();
        foreach (['ines.morel', 'lucas.bernard', 'prof.martin', 'prof.durand'] as $login) {
            $this->submitLogin($client, $login);
            $this->signOut($client);
        }
        $entityManager = $container->get(EntityManagerInterface::class);
        $durand = $this->account($client, 'prof.durand');
        $ines = $this->account($client, 'ines.morel');
        \assert($durand instanceof User && $ines instanceof User);

        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $installer = $container->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $year = new SchoolYear(new \DateTimeImmutable('2043-09-01'), new \DateTimeImmutable('2044-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 Sage correspondances', ClassLevel::First, $at);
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
        $this->submitLogin($client, 'prof.durand');

        return [$mission, $assignment, $copy];
    }
}
