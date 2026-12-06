<?php

declare(strict_types=1);

namespace App\Tests\Controller\Exam;

use App\Tests\Support\PreparesExam;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An exam's supervision through the screens (lot 6, step 6.1d): its author starts the exam from it and
 * comes back to it; the candidate's page notes their presence; a suspension stops every write with the
 * box on the candidate's side, until « Reprendre »; « Ajouter du temps » is a dialog whose reason is
 * required; nobody but the author opens any of it.
 */
final class ExamSupervisionScreensTest extends WebTestCase
{
    use PreparesExam;

    public function testTheAuthorConductsTheExamFromTheSupervision(): void
    {
        [$client, $session, $candidate] = $this->prepareExam();
        $live = '/teacher/exams/'.$session->getId().'/live';
        $dossierId = (int) $candidate->getDossier()?->getId();

        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', $live);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Morel Inès');
        self::assertSelectorTextContains('main', 'Jamais vu');
        $client->submit($crawler->filter('form[action="/teacher/exams/'.$session->getId().'/start"]')->form());
        self::assertResponseRedirects($live);

        // Inès's page asks for her state: she is seen.
        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/d/'.$dossierId.'/exam/state');
        self::assertResponseIsSuccessful();

        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', $live);
        self::assertSelectorTextContains('main', 'Connecté');
        self::assertSelectorTextContains('main', 'En cours');
        self::assertSelectorNotExists('form[action$="/close"]');

        // Suspended: the box on Inès's side, her writes refused.
        $form = $crawler->filter('form[action$="/suspend"]')->form();
        $client->submit($form, ['reason' => '']);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Indiquez le motif de la suspension');
        $crawler = $client->request('GET', $live);
        $client->submit($crawler->filter('form[action$="/suspend"]')->form(), ['reason' => 'Alarme incendie']);
        self::assertResponseRedirects($live);
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Alarme incendie');

        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/d/'.$dossierId);
        self::assertSelectorTextContains('body', 'Épreuve suspendue par votre enseignant');
        $client->request('POST', '/d/'.$dossierId.'/date', ['date' => '2026-05-01']);
        self::assertResponseStatusCodeSame(409);

        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', $live);
        $client->submit($crawler->filter('form[action$="/resume"]')->form());
        self::assertResponseRedirects($live);

        // « Ajouter du temps »: the fragment, a refusal at 422, then the minutes granted.
        $extend = '/teacher/exams/'.$session->getId().'/candidates/'.$candidate->getId().'/extend';
        $crawler = $client->request('GET', $extend);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form();
        $client->submit($form, ['minutes' => '5', 'reason' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Indiquez le motif de la prolongation', (string) $client->getResponse()->getContent());
        $client->submit($form, ['minutes' => '5', 'reason' => 'Coupure réseau du poste 12']);
        self::assertResponseRedirects($live);
        $client->followRedirect();
        self::assertSelectorTextContains('main', "+ 5\u{00A0}min");
    }

    public function testNobodyButTheAuthorOpensIt(): void
    {
        [$client, $session, $candidate] = $this->prepareExam();
        $id = $session->getId();
        foreach (['ines.morel', 'prof.martin'] as $login) {
            $this->examAs($client, $login);
            $client->request('GET', '/teacher/exams/'.$id.'/live');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/teacher/exams/'.$id.'/candidates/'.$candidate->getId().'/extend');
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', '/teacher/exams/'.$id.'/suspend', ['reason' => 'Alarme']);
            self::assertResponseStatusCodeSame(404);
        }
    }
}
