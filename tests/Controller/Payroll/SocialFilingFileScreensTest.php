<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Enum\Payroll\SocialFilingNature;
use App\Service\Payroll\Filing\Neodes\NeodesRubrics;
use App\Tests\Support\PaysLuciePerrin;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The technical file of a filing and its page (lot 13, §§ 4 and 6.4; step 13.4), through HTTP: ines.morel's dossier on
 * 15/03/2026, one employee, Lucie Perrin. What the file says is NeodesFilesTest's; here, who reads it, when, and that the
 * page and the bytes downloaded are one list.
 */
final class SocialFilingFileScreensTest extends WebTestCase
{
    use PaysLuciePerrin;

    private const string FILING = '/payroll/social-portal/filings/DSN-2026-000001';
    private const string MONTH = '/payroll/social-portal/monthly/2026-03';
    private const string LEAVE = '/payroll/social-portal/sick-leave';
    private const array TYPED = ['review' => '1', 'employee' => 'S010', 'firstDay' => '2026-03-09', 'lastWorkedOn' => '2026-03-06', 'expectedEnd' => '2026-03-20', 'noticedOn' => '2026-03-09'];

    /** @return iterable<string, array{string, bool, bool}> the level, a file before the deposit, a sentence a block */
    public static function levels(): iterable
    {
        yield 'guided' => ['guided', true, true];
        yield 'blocking' => ['blocking', true, false];
        yield 'warnings' => ['warnings', false, false];
        yield 'none' => ['none', false, false];
    }

    /** Before the deposit, G and B alone read the file, without a download; once it left, every level reads and takes it. */
    #[DataProvider('levels')]
    public function testTheFileOfAMonthAtEachLevel(string $level, bool $before, bool $explains): void
    {
        [$client, $dossier] = $this->school();
        $this->work($client, $dossier, $level);
        $client->request('GET', $this->url($dossier, self::MONTH.'/file'));
        self::assertResponseStatusCodeSame(404, 'No payslip validated: nothing to write.');
        $this->validatePayslip($client, $dossier);

        $crawler = $client->request('GET', $this->url($dossier, self::MONTH));
        self::assertCount($before ? 1 : 0, $crawler->selectLink('Voir le fichier'));
        $deposit = $crawler->filter('form.px-confirmbar')->form();
        $client->request('GET', $this->url($dossier, self::MONTH.'/file'));
        self::assertResponseStatusCodeSame($before ? 200 : 404);
        $preview = $before ? $this->lines($client) : null;
        if ($before) {
            self::assertCount(0, $client->getCrawler()->selectLink('Télécharger le fichier'));
            self::assertSame($explains, $client->getCrawler()->filter('.px-neodes__purpose')->count() > 0);
        }

        $client->submit($deposit);
        $client->click($client->followRedirect()->selectLink('Voir le fichier')->link());
        self::assertResponseIsSuccessful();
        self::assertSame($explains, $client->getCrawler()->filter('.px-neodes__purpose')->count() > 0);
        $shown = $this->lines($client);
        if (null !== $preview) {
            self::assertSame($preview, $shown, 'The file read before the deposit is the one that left.');
        }
        self::assertCount(1, $client->getCrawler()->selectLink('Télécharger le fichier'));
        $client->request('GET', $this->url($dossier, self::MONTH.'/file'));
        self::assertResponseStatusCodeSame($before ? 200 : 404);
    }

    /** The page and the bytes: one list, line for line; Latin-1, CR-LF, a name that says what it is. */
    public function testWhatIsDownloaded(): void
    {
        [$client, $dossier] = $this->school();
        $this->sql($client, "UPDATE employee SET last_name = 'Lefèvre-D’Arcœur' WHERE dossier_id = ?", $dossier);
        $this->validatePayslip($client, $dossier);
        $client->submit($client->request('GET', $this->url($dossier, self::MONTH))->filter('form.px-confirmbar')->form());

        $page = $client->request('GET', $this->url($dossier, self::FILING.'/file'));
        self::assertSelectorTextContains('.px-portal', 'Simulation : rien n’est transmis');
        self::assertSelectorTextContains('main', 'Ne déposez jamais ce fichier sur net-entreprises.fr.');
        self::assertSelectorTextContains('main', 'Une vraie DSN sans ces rubriques serait refusée.');
        self::assertSelectorTextContains('main', 'S21.G00.40.004');
        self::assertSelectorTextContains('main', 'Seuls les versements à l’Urssaf et aux impôts y sont arrondis à l’euro');
        self::assertCount(0, $page->filter('main a[href^="http"]'), 'No address outside Peyra.');
        $shown = $this->lines($client);

        $client->click($page->selectLink('Télécharger le fichier')->link());
        $response = $client->getResponse();
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=ISO-8859-1');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString('attachment; filename=SIMULATION-DSN-2026-000001.txt', (string) $response->headers->get('Content-Disposition'));
        $bytes = (string) $response->getContent();
        self::assertStringStartsWith("S10.G00.00.001,'PEYRA SIMULATION'\r\n", $bytes);
        self::assertStringEndsWith("'\r\n", $bytes);
        self::assertSame(0, preg_match('/(?<!\r)\n|\r(?!\n)/', $bytes));
        self::assertStringContainsString("S10.G00.00.005,'01'", $bytes);
        self::assertStringContainsString("S21.G00.30.002,'Lef\xE8vre-D'Arcoeur'", $bytes);
        self::assertSame($shown, explode("\r\n", rtrim((string) iconv('ISO-8859-1', 'UTF-8', $bytes))));
        self::assertStringContainsString("S90.G00.90.001,'".\count($shown)."'", $bytes);
    }

    /** An event's file before the deposit, at each level: what was typed, and never the day the anomaly keeps to itself. */
    #[DataProvider('levels')]
    public function testTheFileOfAnEventAtEachLevel(string $level, bool $before, bool $explains): void
    {
        [$client, $dossier] = $this->school();
        $this->work($client, $dossier, $level);
        $review = $client->request('GET', $this->url($dossier, self::LEAVE), self::TYPED);
        $deposit = $review->filter('form.px-confirmbar')->form();
        self::assertCount($before ? 1 : 0, $review->selectLink('Voir le fichier'));
        $crawler = $client->request('GET', $this->url($dossier, self::LEAVE), self::TYPED + ['file' => '1']);
        self::assertResponseIsSuccessful();
        self::assertCount($before ? 1 : 0, $crawler->filter('.px-neodes'));
        $preview = $before ? $this->lines($client) : null;
        if ($before) {
            self::assertContains("S21.G00.60.002,'06032026'", $preview ?? []);
            self::assertSame($explains, $crawler->filter('.px-neodes__purpose')->count() > 0);
            foreach (['08/03/2026', '2026-03-08', '08032026'] as $expected) {
                self::assertStringNotContainsString($expected, $crawler->html(), 'Never the day expected.');
            }
        }

        $client->submit($deposit);
        $client->click($client->followRedirect()->selectLink('Voir le fichier')->link());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('08/03/2026', (string) $client->getResponse()->getContent());
        if (null !== $preview) {
            self::assertSame($preview, $this->lines($client));
        }
    }

    /** A filing rejected has its file too: that is where one reads why. */
    public function testARejectedFilingHasItsFile(): void
    {
        [$client, $dossier] = $this->school();
        $this->work($client, $dossier, 'none');
        $client->submit($client->request('GET', $this->url($dossier, self::LEAVE), ['expectedEnd' => '2026-03-02'] + self::TYPED)->filter('form.px-confirmbar')->form());
        $rejected = $client->followRedirect();
        self::assertSelectorTextContains('main', 'Signalement rejeté');
        $page = $client->click($rejected->selectLink('Voir le fichier')->link());
        self::assertContains("S21.G00.60.003,'02032026'", $this->lines($client));
        self::assertCount(1, $page->selectLink('Revenir au rejet'));
        $client->click($page->selectLink('Télécharger le fichier')->link());
        self::assertStringContainsString("S21.G00.60.003,'02032026'\r\n", (string) $client->getResponse()->getContent());
    }

    /** A norm a year: Peyra writes 2026's, and says so for a filing of another year. */
    public function testAnotherYearIsWrittenIn2026sFormat(): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $client->submit($client->request('GET', $this->url($dossier, self::MONTH))->filter('form.px-confirmbar')->form());
        $client->request('GET', $this->url($dossier, self::FILING.'/file'));
        self::assertSelectorTextNotContains('main', 'Format 2026');
        $this->sql($client, "UPDATE social_filing SET period_start = '2027-03-01' WHERE dossier_id = ?", $dossier);
        $client->request('GET', $this->url($dossier, self::FILING.'/file'));
        self::assertSelectorTextContains('main', 'Format 2026, utilisé ici pour la lecture.');
    }

    public function testNobodyElseReadsTheFile(): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $client->submit($client->request('GET', $this->url($dossier, self::MONTH))->filter('form.px-confirmbar')->form());
        foreach (['/payroll/social-portal/filings/DSN-2026-000009/file', '/payroll/social-portal/filings/DSN-2026-000009/file.txt', '/payroll/social-portal/monthly/2026-13/file'] as $unknown) {
            $client->request('GET', $this->url($dossier, $unknown));
            self::assertResponseStatusCodeSame(404, $unknown);
        }
        $client->request('GET', $this->url($dossier, self::FILING.'/file?employee=S999'));
        self::assertResponseIsSuccessful('An unknown employee shows the first one.');

        foreach (['lucas.bernard' => 404, 'prof.martin' => 200] as $login => $status) {
            $this->signOut($client);
            $this->submitLogin($client, $login);
            foreach ([self::FILING.'/file', self::FILING.'/file.txt', self::MONTH.'/file'] as $page) {
                $client->request('GET', $this->url($dossier, $page));
                self::assertResponseStatusCodeSame($status, $login.' '.$page);
            }
        }
    }

    /** The screen of the month carries the file's own numbers under its headings: each exists, and has its place in a DSN of the month. */
    public function testTheMonthsScreenCarriesTheSameNumbers(): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $numbers = array_unique($client->request('GET', $this->url($dossier, '/payroll/declarations'))->filter('.px-rubric')->each(static fn ($node): string => trim($node->text())));
        self::assertGreaterThan(25, \count($numbers));
        foreach ($numbers as $number) {
            self::assertContains($number, NeodesRubrics::all());
            self::assertTrue(NeodesRubrics::allows($number, SocialFilingNature::Monthly), $number);
        }
    }

    /** @return list<string> the lines of the file the page shows, in order */
    private function lines(KernelBrowser $client): array
    {
        return $client->getCrawler()->filter('.px-neodes__line')->each(static fn ($cell): string => $cell->text(normalizeWhitespace: false));
    }

    private function work(KernelBrowser $client, Dossier $dossier, string $level): void
    {
        $this->sql($client, 'UPDATE user_account SET assistance_level = \''.$level.'\' WHERE id = (SELECT owner_id FROM dossier WHERE id = ?)', $dossier, false);
    }

    private function sql(KernelBrowser $client, string $statement, Dossier $dossier, bool $changes = true): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $rows = (int) $entityManager->getConnection()->executeStatement($statement, [$dossier->getId()]);
        self::assertTrue(!$changes || 1 === $rows);
        $entityManager->clear();
    }
}
