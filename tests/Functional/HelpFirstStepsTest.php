<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Identity\User;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The teacher's help of step 7.8 as the browser sees it: « Premiers pas » on the home - ticked from
 * the facts, hidden and shown again -, the « ? » of a screen, Ctrl K's lines, and the student's 404.
 */
final class HelpFirstStepsTest extends WebTestCase
{
    use BuildsSchool;
    use SignsIn;

    public function testThePathIsTickedFromTheFactsHiddenAndShownAgain(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, 'lucas.bernard');
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $crawler = $client->request('GET', '/teacher');
        self::assertResponseIsSuccessful();
        self::assertCount(6, $crawler->filter('.px-firststeps .px-checks__item'));
        self::assertSame('✓', $crawler->filter('.px-firststeps .px-checks__item')->first()->filter('.px-checks__mark')->text(), 'A class of the year holds a student.');

        $client->submit($crawler->selectButton('Masquer le parcours')->form());
        self::assertResponseRedirects('/teacher');
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('.px-firststeps'));

        $crawler = $client->request('GET', '/teacher/help');
        $client->submit($crawler->selectButton('Afficher le parcours « Premiers pas » sur l’accueil')->form());
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('.px-helpindex__steps'));
        $crawler = $client->request('GET', '/teacher');
        self::assertCount(1, $crawler->filter('.px-firststeps'));
    }

    public function testTheQuestionMarkOpensTheArticleOfTheScreenElseTheContents(): void
    {
        $client = static::createClient();
        $this->submitLogin($client, 'prof.durand');

        $crawler = $client->request('GET', '/teacher/classes');
        self::assertSame('/teacher/help/classes', $crawler->filter('.px-topbar a[aria-label="Aide de cet écran"]')->first()->attr('href'));
        $crawler = $client->request('GET', '/teacher/aide-memoire');
        self::assertSame('/teacher/help', $crawler->filter('.px-topbar a[aria-label="Aide de cet écran"]')->first()->attr('href'));
        self::assertCount(1, $crawler->filter('.px-rail__foot a[href="/teacher/help"]'));
    }

    public function testTheSearchAnswersTheFrameAndAStudentGetsNothing(): void
    {
        $client = static::createClient();
        $this->submitLogin($client, 'prof.durand');
        $client->request('GET', '/teacher/help-search?q=distribuer');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/teacher/help/distribuer', (string) $client->getResponse()->getContent());

        self::ensureKernelShutdown();
        $student = static::createClient();
        $this->submitLogin($student, 'ines.morel');
        $student->request('GET', '/teacher/help-search?q=distribuer');
        self::assertResponseStatusCodeSame(404);
        $student->request('POST', '/teacher/help/first-steps/hide');
        self::assertResponseStatusCodeSame(404);
    }
}
