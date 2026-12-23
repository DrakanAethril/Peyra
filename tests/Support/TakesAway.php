<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Command\Dossier\PrepareTakeAwaysCommand;
use App\Service\Shared\Pdf\NoPdfMemo;
use App\Service\Shared\Pdf\PdfDeferral;
use App\Service\Shared\Pdf\PdfRenderer;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Twig\Environment;

/**
 * « Emporter le dossier » in a test: a Gotenberg that answers « PDFs » holding the very HTML it was
 * posted (so that a text searched in a PDF is a text searched in its page), an archive asked for on the
 * screen, prepared by the command, downloaded and opened.
 */
trait TakesAway
{
    /** How many documents the Gotenberg of the test printed. */
    private int $printed = 0;

    /** Whether it is down. */
    private bool $gotenbergDown = false;

    private function standInGotenberg(KernelBrowser $client): void
    {
        $container = $client->getContainer();
        $directory = $container->getParameter('peyra.take_away_dir');
        (new Filesystem())->remove($directory);
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ($this->gotenbergDown) {
                return new MockResponse('', ['error' => 'Connection refused']);
            }
            ++$this->printed;
            $body = $options['body'] ?? '';
            $posted = '';
            if ($body instanceof \Closure) {
                while ('' !== ($chunk = $body(65536))) {
                    \assert(\is_string($chunk));
                    $posted .= $chunk;
                }
            } elseif (\is_string($body)) {
                $posted = $body;
            }
            self::assertSame(1, preg_match('#<!doctype html.*?</html>#is', $posted, $html));

            return new MockResponse("%PDF-1.7\n".$html[0]);
        });
        $container->set(PdfRenderer::class, new PdfRenderer($http, $container->get(Environment::class), new NullLogger(), 'http://gotenberg.test', \dirname(__DIR__, 2), new NoPdfMemo(), $container->get(PdfDeferral::class)));
    }

    /** « Préparer l'archive » pressed on the screen, by whoever is signed in. */
    private function askForArchive(KernelBrowser $client, int $dossier): void
    {
        $crawler = $client->request('GET', '/d/'.$dossier.'/take-away');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[action="/d/'.$dossier.'/take-away"] input[name="_token"]')->attr('value');
        $client->request('POST', '/d/'.$dossier.'/take-away', ['_token' => $token]);
        self::assertResponseRedirects('/d/'.$dossier.'/take-away');
    }

    private function prepareArchives(KernelBrowser $client): string
    {
        $tester = new CommandTester($client->getContainer()->get(PrepareTakeAwaysCommand::class));
        $tester->execute([]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }

    /** @return array<string, string> the archive downloaded: each file's path and bytes */
    private function downloadArchive(KernelBrowser $client, int $dossier): array
    {
        $client->request('GET', '/d/'.$dossier.'/take-away/archive.zip');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');

        return self::unzip($client->getInternalResponse()->getContent());
    }

    /** @return array<string, string> */
    private static function unzip(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $files;
    }

    /**
     * Every text the archive holds, by file: a spreadsheet opened (it is a zip), a database's rows and its
     * schema, a PDF's page.
     *
     * @param array<string, string> $files
     *
     * @return array<string, string>
     */
    private static function texts(array $files): array
    {
        $texts = [];
        foreach ($files as $name => $bytes) {
            $texts[$name] = html_entity_decode($name."\n".match (true) {
                str_ends_with($name, '.xlsx') => implode("\n", self::unzip($bytes)),
                str_ends_with($name, '.sqlite') => self::everyRow($bytes),
                // The base as the archive's page carries it: read, not only seen as base64.
                'peyra/base.js' === $name => self::everyRow(self::carried($bytes)),
                default => $bytes,
            }, \ENT_QUOTES | \ENT_HTML5);
        }

        return $texts;
    }

    /** What a script of data of `peyra/` carries in base64. */
    private static function carried(string $script): string
    {
        self::assertSame(1, preg_match('/^\(window\.peyra \?\?= \{\}\)\.[a-z]+ = "([A-Za-z0-9+\/=]+)";\n$/D', $script, $match));

        return (string) base64_decode($match[1], true);
    }

    private static function everyRow(string $bytes): string
    {
        $pdo = self::openBase($bytes);
        $text = '';
        foreach ($pdo->query('SELECT name, sql, type FROM sqlite_master')->fetchAll(\PDO::FETCH_NUM) as [$name, $sql, $type]) {
            $rows = 'table' === $type ? $pdo->query('SELECT * FROM '.$name)->fetchAll(\PDO::FETCH_NUM) : [];
            $text .= $name.' '.$sql."\n".json_encode($rows, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
        }

        return $text;
    }

    private static function openBase(string $bytes): \PDO
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-');
        file_put_contents($path, $bytes);
        $pdo = new \PDO('sqlite:'.$path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        // The file stays readable through the open connection.
        $pdo->query('SELECT count(*) FROM sqlite_master')->fetchAll();

        return $pdo;
    }
}
