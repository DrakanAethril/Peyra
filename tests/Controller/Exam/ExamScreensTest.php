<?php

declare(strict_types=1);

namespace App\Tests\Controller\Exam;

use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Enum\Exam\ExamKind;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Nouvelle épreuve » and the exam's sheet through the screens (lot 6, step 6.1a): the four steps, the
 * récapitulatif posted twice for one session, a step whose earlier fields stop the plan drawn again, the
 * settings and a candidate's extra time changed, the session deleted with its title typed; Classe ›
 * Missions does not list the mission given to an exam, Bibliothèque › Distribution marks its distribution.
 */
final class ExamScreensTest extends WebTestCase
{
    use SavesDossiers;
    use BuildsSchool;
    use SignsIn;

    public function testATeacherPreparesChangesAndDeletesAnExam(): void
    {
        [$client, $class, $missionId] = $this->school();
        $date = new \DateTimeImmutable('+3 days')->format('Y-m-d');

        $crawler = $client->request('GET', '/teacher/classes/'.$class->getId().'/exams');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Aucune épreuve');
        $client->click($crawler->selectLink('Nouvelle épreuve')->link());
        self::assertResponseIsSuccessful();

        // Step 2 asked without a subject: step 1 again, with its fault.
        $client->request('GET', '/teacher/exams/new/candidates?class='.$class->getId().'&step=1&kind=mock&duration=120&date='.$date.'&time=14:00&level=none&behaviour=let_enter');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#mission_error', 'Choisissez la mission qui sert de sujet.');

        $query = 'class='.$class->getId().'&step=1&mission='.$missionId.'&kind=mock&duration=120&date='.$date.'&time=14:00&level=none&behaviour=let_enter&documents=calculatrice&production[]=journals';
        $crawler = $client->request('GET', '/teacher/exams/new/candidates?'.$query);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="pick[]"][checked]');
        self::assertSelectorExists('input[name="extra['.$this->ines($client)->getId().']"][value="33"]');
        $crawler = $client->request('GET', '/teacher/exams/new/summary?'.$query.'&picked=1&pick[]='.$this->ines($client)->getId().'&extra['.$this->ines($client)->getId().']=33');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '1 candidat, dont 1 à temps majoré ; 1 copie neuve du modèle');

        $form = $crawler->filter('form[action="/teacher/exams/new"]')->form();
        $values = $form->getPhpValues();
        $client->request('POST', '/teacher/exams/new', $values);
        self::assertResponseStatusCodeSame(303);
        $location = (string) $client->getResponse()->headers->get('Location');
        $client->request('POST', '/teacher/exams/new', $values);
        self::assertSame($location, $client->getResponse()->headers->get('Location'), 'Le même récapitulatif renvoyé : la même épreuve.');
        $sessions = $client->getContainer()->get(ExamSessionRepository::class)->findByClass($class);
        self::assertCount(1, $sessions);
        $session = $sessions[0];
        self::assertSame('Requêtes SQL sur le dossier', $session->getTitle());

        $crawler = $client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Morel Inès');

        // The settings, F10.
        $form = $crawler->filter('#exam-form')->form();
        $form['title'] = 'E5 blanche';
        $form['kind'] = 'exam';
        $client->submit($form);
        self::assertResponseRedirects($location);
        $session = $this->reload($client, $session);
        self::assertSame('E5 blanche', $session->getTitle());
        self::assertSame(ExamKind::Exam, $session->getKind());

        // A candidate's extra time.
        $crawler = $client->request('GET', $location);
        $form = $crawler->filter('#exam-extra-time')->form();
        $id = $client->getContainer()->get(ExamCandidateRepository::class)->findBySession($session)[0]->getId();
        $form['extra['.$id.']'] = '50';
        $client->submit($form);
        self::assertResponseRedirects($location);
        $session = $this->reload($client, $session);
        $candidate = $client->getContainer()->get(ExamCandidateRepository::class)->findBySession($session)[0];
        self::assertSame(50, $candidate->getExtraTimePercent());

        // Classe › Missions does not list the exam's mission; the distribution carries the badge.
        $client->request('GET', '/teacher/classes/'.$class->getId().'/missions');
        self::assertSelectorTextNotContains('main', 'Requêtes SQL sur le dossier');
        $client->request('GET', '/teacher/library/distributions');
        self::assertSelectorTextContains('main table', 'E5 blanche');

        // Deleted, its title typed.
        $crawler = $client->request('GET', $location.'/delete');
        $form = $crawler->filter('#exam-delete')->form();
        $form['confirmTitle'] = 'E5';
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $form = $client->getCrawler()->filter('#exam-delete')->form();
        $form['confirmTitle'] = 'E5 blanche';
        $client->submit($form);
        self::assertResponseRedirects('/teacher/classes/'.$class->getId().'/exams');
        $client->getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame([], $client->getContainer()->get(ExamSessionRepository::class)->findByClass($class));
    }

    /** @return array{KernelBrowser, SchoolClass, int} */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->ines($client);
        $ines->setExtraTimePercent(33);
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);
        $template = $this->savedDossier(DossierKind::Template, null);
        $mission = $client->getContainer()->get(MissionSheet::class)->create($template, 'Requêtes SQL sur le dossier', $durand, new \DateTimeImmutable('2026-11-28'));
        $class = $client->getContainer()->get(EntityManagerInterface::class)->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.');

        return [$client, $class, (int) $mission->getId()];
    }

    private function ines(KernelBrowser $client): User
    {
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);

        return $ines;
    }

    private function reload(KernelBrowser $client, ExamSession $session): ExamSession
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(ExamSession::class, $session->getId()) ?? throw new \LogicException('Kept.');
    }
}
