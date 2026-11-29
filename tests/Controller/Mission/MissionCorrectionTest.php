<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Mission\MissionAssessmentRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * La correction comparée (step 2.11b): prof.durand's answer key expects the purchase FA-1 on 601000
 * and the bank fees RLV-1; Lucas posts the purchase on 607000 and forgets the fees, Manon does
 * nothing. The correction shows Lucas's gaps by student and by error, the copy face to the answer
 * key, saves the positioning decided and goes to the next copy; before the publication Lucas reads
 * nothing, after it his gaps and his positioning - never the answer key's other entries. Nobody but
 * the distribution's author reaches the correction, students included.
 */
final class MissionCorrectionTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    public function testATeacherCorrectsPositionsAndPublishes(): void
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
        $mission = $container->get(MissionSheet::class)->create($template, 'Mars', $durand, $now);
        $mission->aimAt(['A1.5']);
        $answerKeys = $container->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $durand, $now);
        $context->within($copy, function () use ($copy): void {
            $this->entry($copy, 'ACH', '2026-03-12', 'FA-1', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
            $this->entry($copy, 'BQ', '2026-03-14', 'RLV-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $answerKeys->record($mission, $durand, $now);
        $given = (int) $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now)->getId();
        $lucas = $dossiers['lucas.bernard'];
        $context->within($lucas, function () use ($lucas): void {
            $this->entry($lucas, 'ACH', '2026-03-12', 'FA-1', ['607000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
        });
        $context->reset();
        $correction = '/teacher/missions/'.$given.'/correction';

        $client->request('GET', $correction);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Lucas');
        $client->request('GET', $correction.'?view=errors');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'FA-1 : compte 607000 au lieu de 601000');
        self::assertSelectorTextContains('table', 'Écriture manquante : pièce RLV-1');
        // The live follow-up reads the same comparison (maquette 6, review 2.12b): where the class
        // stumbles, and each copy's conforming entries.
        $crawler = $client->request('GET', '/teacher/missions/'.$given.'/follow');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('FA-1 : compte 607000 au lieu de 601000', $crawler->filter('.px-meters')->text());
        self::assertSelectorTextContains('table', 'Écritures conformes');

        $crawler = $client->request('GET', $correction.'/'.$lucas->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Attendu');
        self::assertSelectorTextContains('main', 'Compte');
        self::assertSelectorTextContains('main', 'Même écart chez 1 autre étudiant', 'Manon also misses RLV-1');
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $client->request('POST', $correction.'/'.$lucas->getId(), ['_token' => $token, 'levels' => ['A1.5' => '2'], 'comment' => 'Le port est une charge à part.']);
        self::assertResponseRedirects($correction.'/'.$dossiers['manon.chevalier']->getId(), 303, 'saved, then the next copy');
        $assessment = $container->get(MissionAssessmentRepository::class)->findOneBy(['dossier' => $lucas->getId()]);
        self::assertNotNull($assessment);
        self::assertSame('Le port est une charge à part.', $assessment->getComment());

        // Before the publication: nothing for Lucas; the correction is never a student's.
        $received = '/d/'.$lucas->getId().'/mission/'.$given.'/correction';
        $this->signOut($client);
        $this->submitLogin($client, 'lucas.bernard');
        $client->request('GET', $received);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $correction);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $correction.'/'.$lucas->getId());
        self::assertResponseStatusCodeSame(404);
        $this->signOut($client);

        $this->submitLogin($client, 'prof.durand');
        $crawler = $client->request('GET', $correction);
        $token = (string) $crawler->filter('form[action$="/publish"] input[name="_token"]')->attr('value');
        $client->request('POST', $correction.'/publish', ['_token' => $token]);
        self::assertResponseRedirects($correction, 303);
        $this->signOut($client);

        $this->submitLogin($client, 'lucas.bernard');
        $client->request('GET', '/d/'.$lucas->getId());
        self::assertSelectorExists('a[href="'.$received.'"]');
        $client->request('GET', $received);
        self::assertResponseIsSuccessful();
        $page = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('FA-1 : compte 607000 au lieu de 601000', $page);
        self::assertStringContainsString('En cours d’acquisition', $page);
        self::assertStringContainsString('Le port est une charge à part.', $page);
        self::assertStringNotContainsString('627000', $page, 'the answer key’s missing entry is named by its pièce, never shown');
        self::assertStringNotContainsString('12,50', $page);
        $this->signOut($client);

        // Another student does not read Lucas's.
        $this->submitLogin($client, 'manon.chevalier');
        $client->request('GET', $received);
        self::assertResponseStatusCodeSame(404);
    }
}
