<?php

declare(strict_types=1);

namespace App\Tests\Controller\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Entity\SqlLab\SqlQuery;
use App\Enum\Dossier\DossierKind;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Dossier\DossierContext;
use App\Service\SqlLab\SqlResult;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use App\Tests\Support\TakesAway;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The page an archive opens without a server (step 6.4b), as it is written: nothing it could ask of a network,
 * nothing of the dossier read as HTML, the policy that names its two inline texts. The archives are left in
 * `var/browser/take-away/` with Peyra's own figures, where tests/browser/take-away.mjs opens them in a real browser
 * (tests/README.md): one whole, one whose mission closes everything but payroll.
 */
final class TakeAwayPageTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;
    use TakesAway;

    private const string LABEL = '<img src=x onerror="document.title=1">';
    private const string TITLE = 'Soldes </script><script>document.title=2</script>';

    public function testTheArchiveOpensByItself(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->standInGotenberg($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel') ?? throw new \LogicException('Signed in.');
        $dossier = $this->savedDossier(DossierKind::Student, $ines);
        $this->installPlan($dossier);
        $this->prepareLedger($dossier);
        $this->entry($dossier, 'ACH', '2026-01-12', 'FA-77', ['607000 D 1000.10', '445660 D 200.02', '401000/F0001 C 1200.12'], true, self::LABEL);
        $this->entry($dossier, 'VTE', '2026-02-02', 'FV-1', ['411000/C0019 D 3600.00', '701000 C 3000.00', '445710 C 600.00'], true, 'Vente de février');
        $this->entry($dossier, 'BQ', '2026-03-01', 'VIR-1', ['512000 D 600.00', '411000/C0019 C 600.00'], false, 'Acompte');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new SqlQuery($dossier, self::TITLE, "SELECT compte, SUM(debit) AS debit\nFROM ligne_ecriture -- </script>\nGROUP BY compte", new SqlResult(['compte'], [['401000']]), new \DateTimeImmutable('2026-11-28 10:00')));
        $entityManager->flush();
        $balance = $this->balance($dossier);
        $id = (int) $dossier->getId();
        static::getContainer()->get(DossierContext::class)->reset();
        $entityManager->clear();

        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $files = $this->downloadArchive($client, $id);

        // Nothing asked of a network, nothing parsed as HTML, whatever the browser's own refusal.
        self::assertDoesNotMatchRegularExpression('/innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(|new Function|fetch\(|XMLHttpRequest|WebSocket|sendBeacon|localStorage|sessionStorage|indexedDB|\bimport[ ({]|^export /m', $files['peyra/page.js']);
        self::assertDoesNotMatchRegularExpression('#(src|href)="(?!data:|peyra/|\#)#', $files['index.html']);
        self::assertDoesNotMatchRegularExpression('#@import|url\((?!"data:)#', $files['peyra/page.css'].$files['peyra/impression.css']);
        self::assertStringContainsString("connect-src 'none'", html_entity_decode($files['index.html'], \ENT_QUOTES | \ENT_HTML5));
        self::assertStringContainsString('worker-src blob:;', html_entity_decode($files['index.html'], \ENT_QUOTES | \ENT_HTML5), 'Une requête sans fin s’arrête : elle court dans un worker.');
        foreach (['style', 'script'] as $tag) {
            self::assertSame(1, preg_match('#<'.$tag.'>(.*?)</'.$tag.'>#s', $files['index.html'], $inline));
            self::assertStringContainsString("'sha256-".base64_encode(hash('sha256', $inline[1], true))."'", html_entity_decode($files['index.html'], \ENT_QUOTES | \ENT_HTML5));
        }
        self::assertStringNotContainsString('Morel', $files['index.html'], 'La page ne porte aucune donnée.');

        // A title written by a student closes no script.
        self::assertStringNotContainsString('</script', $files['peyra/donnees.js']);
        self::assertStringContainsString('\u003C/script\u003E', $files['peyra/donnees.js']);
        self::assertSame($files['base/dossier.sqlite'], self::carried($files['peyra/base.js']));
        self::assertSame((string) file_get_contents(\dirname(__DIR__, 4).'/assets/sqljs/sql-wasm.wasm'), self::carried($files['peyra/moteur.js']));

        $this->leave($files, ['balance' => $balance, 'label' => self::LABEL, 'title' => self::TITLE, 'entries' => 3]);
    }

    /** @return list<array{string, int, int}> each account, its debits and its credits in cents, as Peyra's balance says them */
    private function balance(Dossier $dossier): array
    {
        $rows = [];
        foreach (static::getContainer()->get(LedgerReader::class)->trialBalance($dossier, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), EntryScope::WithDrafts) as $row) {
            $rows[] = [$row->account->getNumber(), $row->totals->debit->jsonSerialize(), $row->totals->credit->jsonSerialize()];
        }
        self::assertCount(7, $rows);

        return $rows;
    }

    /**
     * @param array<string, string> $files
     * @param array<string, mixed>  $expected
     */
    private function leave(array $files, array $expected): void
    {
        $filesystem = new Filesystem();
        $directory = \dirname(__DIR__, 4).'/var/browser/take-away';
        $filesystem->remove($directory);
        $filesystem->dumpFile($directory.'/expected.json', json_encode($expected, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        foreach ($files as $name => $bytes) {
            $filesystem->dumpFile($directory.'/whole/'.$name, $bytes);
            $filesystem->dumpFile($directory.'/payroll/'.$name, $bytes);
        }
        $base = $directory.'/payroll/base/dossier.sqlite';
        $pdo = new \PDO('sqlite:'.$base, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach (['ligne_ecriture', 'ecriture', 'journal', 'reglement', 'ligne_facture', 'facture', 'mouvement_stock', 'article', 'immobilisation'] as $table) {
            $pdo->exec('DROP TABLE '.$table);
        }
        unset($pdo);
        $filesystem->dumpFile($directory.'/payroll/peyra/base.js', '(window.peyra ??= {}).base = "'.base64_encode((string) file_get_contents($base)).'";'."\n");
    }
}
