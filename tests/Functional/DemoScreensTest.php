<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every screen of the demonstration dossier, reached as a teacher reaches it - by the links of its
 * home and of each screen opened, two addresses at most per route shape -, answers without a
 * server error (step 7.5). The smoke test opens each screen on a small dossier; this one opens them
 * on Menuiserie Vasseur's quarter, where a section has movements and a list its rows: the analytic
 * ledger answered 500 there and nowhere else. Exports, PDFs and gestures are left to their own tests.
 */
final class DemoScreensTest extends WebTestCase
{
    use SignsIn;

    /** Links not followed: gestures (sign-out, delete…), files, and the development routes. */
    private const string SKIP = '#/logout|/_dev/|/delete|/withdraw|/reset|/restore|/abandon|/retry|/return|\.(pdf|csv|xlsx|sqlite|txt)(\?|$)|/export|/download|/file(\?|$)#';

    public function testEveryScreenOfTheDemonstrationAnswers(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $client->getContainer()->get(RegulatorySync::class)->run($at);
        $installer = $client->getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $demo = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $this->submitLogin($client, 'prof.martin');

        $prefix = '/d/'.$demo->getId();
        $queue = [$prefix];
        $seen = [];
        $shapes = [];
        $failed = [];
        $opened = 0;
        while ([] !== $queue) {
            $path = array_shift($queue);
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $shape = (string) preg_replace(['#\?.*$#', '#/\d+(?=/|$)#', '#/[A-Z][A-Z0-9-]*\d[A-Z0-9-]*(?=/|$)#'], ['', '/{n}', '/{code}'], $path);
            $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
            if ($shapes[$shape] > 2) {
                continue;
            }
            $crawler = $client->request('GET', $path);
            ++$opened;
            $status = $client->getResponse()->getStatusCode();
            if ($status >= 500) {
                $failed[] = $status.' '.$path;
                continue;
            }
            if (200 !== $status) {
                continue;
            }
            foreach ($crawler->filter('a[href^="'.$prefix.'"]')->each(static fn ($link): string => (string) $link->attr('href')) as $href) {
                if (1 !== preg_match(self::SKIP, $href) && !isset($seen[$href])) {
                    $queue[] = $href;
                }
            }
        }

        self::assertSame([], $failed, 'Un écran du dossier de démonstration répond une erreur.');
        self::assertGreaterThan(150, $opened, 'Le parcours atteint les écrans des modules.');
    }
}
