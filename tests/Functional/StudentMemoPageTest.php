<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\Help\StudentMemo;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The aide-mémoire (step 7.3) is generated: a shortcut of the browser's registry that is missing
 * from the page, or an entry state printed otherwise than the screens print it, fails here.
 */
final class StudentMemoPageTest extends WebTestCase
{
    use SignsIn;

    public function testTheStudentAndTheTeacherReadTheRegistryAndTheStatesOnThePage(): void
    {
        foreach (['ines.morel' => '/dossiers/aide-memoire', 'prof.durand' => '/teacher/aide-memoire'] as $login => $url) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $crawler = $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);

            $text = $crawler->filter('main')->text();
            $memo = self::getContainer()->get(StudentMemo::class);
            $keys = $crawler->filter('main kbd')->each(static fn ($k): string => $k->text());
            foreach ($memo->shortcuts() as $shortcut) {
                self::assertStringContainsString($shortcut['label'], $text, $login.' : '.$shortcut['combo']);
                self::assertContains($shortcut['key'], $keys, $login.' : '.$shortcut['combo']);
            }
            self::assertNotEmpty($memo->gridShortcuts());
            foreach ($memo->gridShortcuts() as $shortcut) {
                self::assertStringContainsString($shortcut['label'], $text, $login.' : grille '.$shortcut['combo']);
                self::assertContains($shortcut['key'], $keys, $login.' : grille '.$shortcut['combo']);
            }
            foreach ($memo->entryStates() as $state) {
                self::assertStringContainsString($state->label(), $text, $login);
            }
        }
    }
}
