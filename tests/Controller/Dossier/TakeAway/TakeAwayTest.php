<?php

declare(strict_types=1);

namespace App\Tests\Controller\Dossier\TakeAway;

use App\Command\Dossier\AdvanceTakeAwaysCommand;
use App\Command\Dossier\DemoInstallCommand;
use App\Command\Dossier\PrepareTakeAwaysCommand;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\TakeAway;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Identity\User;
use App\Entity\Sales\TillReport;
use App\Enum\Dossier\TakeAwayState;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\Payroll\SocialAnomalyCode;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Dossier\TakeAwayRepository;
use App\Service\Document\VatLine;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\TakeAway\TakeAwayLauncher;
use App\Service\Dossier\TakeAway\TakeAwayPlan;
use App\Service\Dossier\TakeAway\TakeAwayPreparation;
use App\Service\Dossier\TakeAway\TakeAwayPrinter;
use App\Service\Dossier\TakeAway\TakeAwayReader;
use App\Service\Dossier\TakeAway\TakeAwayWorkshop;
use App\Service\EInvoicing\EReporting\EReportingB2cLine;
use App\Service\EInvoicing\EReporting\EReportingB2cPaymentLine;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use App\Tests\Support\SignsIn;
use App\Tests\Support\SocialFilingFixtures;
use App\Tests\Support\TakesAway;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

/**
 * « Emporter le dossier » (lot 6, step 6.4a) on the trial case `mini`, prof.martin its reader: what the archive holds
 * and that its figures are the screens', the askings (replaced, taken up again, given up, refused past the quota), a
 * Gotenberg that is down, whose archive it is, and its end with the dossier.
 */
final class TakeAwayTest extends WebTestCase
{
    use SignsIn;
    use SocialFilingFixtures;
    use TakesAway;

    public function testItHoldsTheWholeDossierAndSaysWhatItsScreensSay(): void
    {
        [$client, $id] = $this->mini();
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $files = $this->downloadArchive($client, $id);

        $expected = [
            'index.html', 'peyra/page.js', 'peyra/page.css', 'peyra/impression.css', 'peyra/sqlite.js', 'peyra/moteur.js', 'peyra/base.js', 'peyra/donnees.js', 'peyra/LICENCES.txt',
            'LISEZ-MOI.txt', 'base/dossier.sqlite', 'manifeste.json', 'piste-audit.xlsx',
            'etats/journaux-2026.pdf', 'etats/journaux-2026.xlsx', 'etats/grand-livre-2026.pdf', 'etats/grand-livre-2026.xlsx',
            'etats/balance-generale-2026.pdf', 'etats/balance-generale-2026.xlsx', 'etats/balance-des-tiers-2026.pdf', 'etats/balance-des-tiers-2026.xlsx',
            'etats/balance-agee-clients.pdf', 'etats/balance-agee-clients.xlsx', 'etats/balance-agee-fournisseurs.pdf', 'etats/balance-agee-fournisseurs.xlsx',
            'etats/echeancier-clients.xlsx', 'etats/echeancier-fournisseurs.xlsx',
            'etats/comptes-annuels.pdf', 'etats/bilan.xlsx', 'etats/compte-de-resultat.xlsx', 'etats/soldes-intermediaires-de-gestion.xlsx',
            'etats/immobilisations.pdf', 'etats/immobilisations.xlsx', 'etats/livre-de-paie-2026-01.pdf',
        ];
        self::assertSame([], array_values(array_diff($expected, array_keys($files))));
        self::assertCount(2, preg_grep('#^paie/2026-01-.*\.pdf$#', array_keys($files)) ?: [], 'Un bulletin par salarié.');
        foreach (array_keys($files) as $name) {
            self::assertMatchesRegularExpression('#^[A-Za-z0-9._/-]+$#', $name, 'Ni accent ni espace dans un nom.');
        }

        // The FEC is the screen's, to the byte, under its legal name.
        $fec = array_values(preg_grep('#^fec/#', array_keys($files)) ?: []);
        self::assertCount(1, $fec);
        self::assertMatchesRegularExpression('#^fec/\d{9}FEC20261231\.txt$#', $fec[0]);
        $client->request('GET', '/d/'.$id.'/closing/fec/download?exercise=2026');
        self::assertSame($client->getInternalResponse()->getContent(), $files[$fec[0]]);

        // The base's totals are the balance's, which the archive's own PDF prints.
        $base = self::openBase($files['base/dossier.sqlite']);
        $sums = $base->query('SELECT printf(\'%.2f\', SUM(debit)), printf(\'%.2f\', SUM(credit)) FROM ligne_ecriture')->fetch(\PDO::FETCH_NUM);
        self::assertIsArray($sums);
        self::assertIsString($sums[0]);
        self::assertSame($sums[0], $sums[1]);
        $total = str_replace([' ', "\u{A0}", "\u{202F}"], '', html_entity_decode(strip_tags($files['etats/balance-generale-2026.pdf'])));
        self::assertStringContainsString(str_replace('.', ',', $sums[0]), $total);

        // The manifest names every file but itself, with its weight and its print.
        $manifest = json_decode($files['manifeste.json'], true);
        self::assertIsArray($manifest);
        self::assertIsList($manifest['fichiers']);
        self::assertSame('peyra-archive/1', $manifest['format']);
        self::assertSame([], $manifest['manquants']);
        $listed = [];
        foreach ($manifest['fichiers'] as $file) {
            self::assertIsArray($file);
            self::assertIsString($file['chemin']);
            $listed[] = $file['chemin'];
            self::assertSame([\strlen($files[$file['chemin']]), hash('sha256', $files[$file['chemin']])], [$file['taille'], $file['sha256']], $file['chemin']);
        }
        self::assertEqualsCanonicalizing(array_values(array_diff(array_keys($files), ['manifeste.json'])), $listed);
        self::assertStringContainsString('Données lues le', $files['LISEZ-MOI.txt']);
        self::assertStringNotContainsString('N’ONT PAS PU', $files['LISEZ-MOI.txt']);

        // A second archive replaces the first, which stays downloadable meanwhile; nothing is printed twice. What nobody can
        // download any more - an account deleted, a preparation killed after its upload - goes with it.
        $orphan = 'archives/'.$id.'/'.str_repeat('0', 32).'.zip';
        $client->getContainer()->get('documents.storage')->write($orphan, 'PK');
        $printed = $this->printed;
        $first = $this->takeAway($client, $id)->getFileKey();
        $this->askForArchive($client, $id);
        $this->downloadArchive($client, $id);
        $this->prepareArchives($client);
        $second = $this->takeAway($client, $id)->getFileKey();
        self::assertNotSame($first, $second);
        self::assertSame([$second], $this->stored($client, $id));
        self::assertLessThan(5, $this->printed - $printed, 'Les pages inchangées viennent des impressions gardées.');

        // It goes with its dossier.
        $container = $client->getContainer();
        $container->get(DossierEraser::class)->deleteDossier($container->get(EntityManagerInterface::class)->find(Dossier::class, $id) ?? throw new \LogicException('Installed.'));
        self::assertSame([], $this->stored($client, $id));
        self::assertEquals(0, $container->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM dossier_take_away WHERE dossier_id = ?', [$id]));
    }

    /** What the social portal accepted goes with the payroll (step 13.5); a rejection is no filing, and a dossier without any says nothing of it. */
    public function testTheFilingsOfTheSocialPortalGoWithThePayroll(): void
    {
        [$client, $id] = $this->mini();
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $without = $this->downloadArchive($client, $id);
        foreach (self::texts($without) as $name => $text) {
            if (!str_starts_with($name, 'peyra/')) {
                self::assertStringNotContainsString('DSN', $text, $name);
            }
        }

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $dossier = $entityManager->find(Dossier::class, $id) ?? throw new \LogicException('Installed.');
        $container->get(DossierContext::class)->within($dossier, static function () use ($entityManager, $dossier): void {
            foreach ([
                self::monthlyFiling($dossier, '2026-04-02'),
                self::monthlyFiling($dossier, '2026-04-10', 2, [], 'DSN-2026-000001'),
                self::monthlyFiling($dossier, '2026-04-12', 3, [SocialAnomalyCode::NirMissing]),
                self::contractEndFiling($dossier),
            ] as $filing) {
                $entityManager->persist($filing);
            }
            $entityManager->flush();
        });
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $files = $this->downloadArchive($client, $id);

        $added = array_values(array_diff(array_keys($files), array_keys($without)));
        sort($added);
        self::assertSame([
            'paie/DSN/DSN-2026-000001-accuse.pdf', 'paie/DSN/DSN-2026-000002-accuse.pdf',
            'paie/DSN/DSN-2026-000010-accuse.pdf', 'paie/DSN/DSN-2026-000010-attestation.pdf',
            'paie/DSN/SIMULATION-DSN-2026-000001.txt', 'paie/DSN/SIMULATION-DSN-2026-000002.txt', 'paie/DSN/SIMULATION-DSN-2026-000010.txt',
        ], $added);
        self::assertSame([], array_diff(array_keys($without), array_keys($files)));
        self::assertStringContainsString('Simulation', $files['paie/DSN/DSN-2026-000010-attestation.pdf']);
        $client->request('GET', '/d/'.$id.'/payroll/social-portal/filings/DSN-2026-000002/file.txt');
        self::assertResponseIsSuccessful();
        self::assertSame($client->getInternalResponse()->getContent(), $files['paie/DSN/SIMULATION-DSN-2026-000002.txt']);
        self::assertStringContainsString('paie/DSN/', $files['LISEZ-MOI.txt']);
        self::assertStringNotContainsString('N’ONT PAS PU', $files['LISEZ-MOI.txt']);
        self::assertSame($without['base/dossier.sqlite'], $files['base/dossier.sqlite'], 'La base du requêteur ne change pas.');
        $manifest = json_decode($files['manifeste.json'], true);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['fichiers']);
        self::assertCount(7, array_keys(array_column($manifest['fichiers'], 'type'), 'dsn', true));
        self::assertStringContainsString('Accusé de dépôt DSN-2026-000002', $files['peyra/donnees.js']);
    }

    /** The days of the till up to the dossier's date and what the platform accepted (step 15.2); a dossier without any says nothing of them. */
    public function testTheTillAndTheEReportingAreAmongTheStates(): void
    {
        [$client, $id] = $this->mini();
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $without = $this->downloadArchive($client, $id);
        self::assertSame([], preg_grep('#tickets-z|e-reporting#', array_keys($without)) ?: []);
        self::assertStringNotContainsString('eporting', $without['LISEZ-MOI.txt']);

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $dossier = $entityManager->find(Dossier::class, $id) ?? throw new \LogicException('Installed.');
        $today = $dossier->getDossierDate();
        $container->get(DossierContext::class)->within($dossier, static function () use ($entityManager, $dossier, $today): void {
            $sold = ['B' => [new VatLine('5.5', Money::cents(20_000), Money::cents(1_100))], 'S' => [new VatLine('10', Money::cents(51_234), Money::cents(5_123))]];
            // The dossier entered the e-reporting the day before: its screens show nothing earlier (15.R).
            $settings = new EInvoicingSettings($dossier);
            $settings->describe($settings->getCompanySize(), null, $today->modify('-1 day'), $settings->getPlatformName(), $settings->getPlatformNumber());
            $entityManager->persist($settings);
            $entityManager->persist(new TillReport($dossier, 'Z-AVANT', $today->modify('-2 days'), $sold, Money::zero(), null));
            $entityManager->persist(new TillReport($dossier, 'Z-VEILLE', $today->modify('-1 day'), $sold, Money::cents(1_230), null));
            $entityManager->persist(new TillReport($dossier, 'Z-A-VENIR', $today->modify('+1 day'), $sold, Money::zero(), null));
            $transactions = new EReportingContent('123456782', false, [new EReportingB2cLine($today->modify('-1 day'), 'TPS1', '10', Money::cents(51_234), Money::cents(5_123), [['id' => null, 'number' => 'Z-VEILLE']])], [
                new EReportingInternationalLine(EReportingInternationalLine::PURCHASE, null, 'invoice', 'IT-77', $today, 'Fornitore Esempio', 'IT', null, 'LB', null, null, [new VatLine('20', Money::cents(90_000), Money::cents(18_000))]),
            ]);
            $payments = new EReportingContent('123456782', false, [], [], [], [new EReportingB2cPaymentLine($today, '20', Money::cents(50_000), [['id' => null, 'number' => 'FV-1'], ['id' => null, 'number' => 'FV-2']])]);
            $file = static fn (EReportingKind $kind, string $number, EReportingContent $content, array $faults): EReportingFiling => new EReportingFiling($dossier, $kind, $today->modify('-10 days'), $today, $number, $content, $today, $today->modify('+10 days'), $faults, null);
            $entityManager->persist($file(EReportingKind::Transactions, 'ER-2026-000001', $transactions, [new PortalFault('REJ_PER', 'Période non échue', 'Essai.')]));
            $entityManager->persist($file(EReportingKind::Transactions, 'ER-2026-000002', $transactions, []));
            $entityManager->persist($file(EReportingKind::Payments, 'ER-2026-000003', $payments, []));
            $entityManager->flush();
        });
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $files = $this->downloadArchive($client, $id);

        self::assertSame(['etats/e-reporting.xlsx', 'etats/tickets-z.xlsx'], array_values(array_intersect(['etats/e-reporting.xlsx', 'etats/tickets-z.xlsx'], array_diff(array_keys($files), array_keys($without)))));
        self::assertSame([], array_diff(array_keys($without), array_keys($files)));
        $day = $today->modify('-1 day')->format('d/m/Y');
        self::assertSame([
            [$day, 'Z-VEILLE', 'Livraison de biens', '5.5', '200', '11'],
            [$day, 'Z-VEILLE', 'Prestation de services', '10', '512.34', '51.23'],
        ], self::cells($files['etats/tickets-z.xlsx']), 'Ni le ticket du lendemain, ni celui d’avant l’entrée, ni l’encaissé pour un tiers.');
        self::assertSame([
            ['ER-2026-000002', 'Transactions', 'Ventes à des particuliers', $day, 'Z-VEILLE', '', '', 'TPS1', '10', '512.34', '51.23', ''],
            ['ER-2026-000002', 'Transactions', 'Achat hors de France', $today->format('d/m/Y'), 'IT-77', 'Fornitore Esempio', 'IT', 'LB', '20', '900', '180', ''],
            ['ER-2026-000003', 'Paiements', 'Encaissements de particuliers', $today->format('d/m/Y'), 'FV-1, FV-2', '', '', '', '20', '', '', '500'],
        ], array_map(static fn (array $row): array => [...\array_slice($row, 0, 2), ...\array_slice($row, 6)], self::cells($files['etats/e-reporting.xlsx'])), 'Ni le rejet.');
        self::assertStringContainsString('E-reporting transmis (tableur)', $files['peyra/donnees.js']);
        self::assertStringNotContainsString('N’ONT PAS PU', $files['LISEZ-MOI.txt']);
    }

    /** @return list<list<string>> the rows of a spreadsheet under its header, each cell as text */
    private static function cells(string $xlsx): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-');
        file_put_contents($path, $xlsx);
        $reader = new Reader();
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_values(array_map(static fn (mixed $value): string => $value instanceof \DateTimeInterface ? $value->format('d/m/Y') : (\is_scalar($value) ? (string) $value : ''), $row->toArray()));
            }
        }
        $reader->close();
        unlink($path);
        $width = \count($rows[0] ?? []);

        return array_map(static fn (array $row): array => array_pad($row, $width, ''), \array_slice($rows, 1));
    }

    public function testAStoppedPreparationGoesOnWhereItWas(): void
    {
        [$client, $id] = $this->mini();
        $this->askForArchive($client, $id);

        // The work as a container killed in the middle leaves it: read, six pages printed, « en préparation ».
        $container = $client->getContainer();
        $takeAway = $this->takeAway($client, $id);
        $container->get(TakeAwayRepository::class)->start((int) $takeAway->getId(), $takeAway->getToken(), 1);
        $plan = $container->get(TakeAwayReader::class)->read($takeAway->getDossier(), $takeAway->getPerson(), $container->get(TakeAwayWorkshop::class)->open($takeAway->getToken()), new \DateTimeImmutable('2026-12-23 08:00'), static fn (): null => null);
        self::assertInstanceOf(TakeAwayPlan::class, $plan);
        $plan->save();
        self::assertNull($container->get(TakeAwayPrinter::class)->print($plan, static fn (int $pages): bool => $pages < 5));
        self::assertSame(5, $this->printed);
        $pages = \count(array_unique(array_filter(array_column($plan->files, 'page'))));
        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', '/d/'.$id.'/take-away');
        self::assertSelectorTextContains('#take-away', 'L’archive se prépare');

        $this->prepareArchives($client);
        self::assertSame($pages, $this->printed, 'Rien n’est imprimé deux fois.');
        self::assertSame('2026-12-23 08:00', $this->takeAway($client, $id)->getReadAt()?->format('Y-m-d H:i'), 'La lecture n’est pas refaite.');
        $this->downloadArchive($client, $id);

        // Stopped three times, it is a failure that is asked again.
        $this->askForArchive($client, $id);
        $container->get(Connection::class)->executeStatement('UPDATE dossier_take_away SET attempts = 3');
        $container->get(EntityManagerInterface::class)->clear();
        $this->prepareArchives($client);
        $client->request('GET', '/d/'.$id.'/take-away');
        self::assertSelectorTextContains('#take-away .px-alert', TakeAwayPreparation::STOPPED);
        self::assertSelectorTextContains('#take-away form button', 'Réessayer');
        $this->downloadArchive($client, $id);
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        self::assertSame(TakeAwayState::Ready, $this->takeAway($client, $id)->getState());
    }

    public function testAPrinterThatIsDownDoesNotLoseTheArchive(): void
    {
        [$client, $id] = $this->mini();
        $this->gotenbergDown = true;
        $this->askForArchive($client, $id);
        $this->prepareArchives($client);
        $files = $this->downloadArchive($client, $id);

        self::assertSame([], preg_grep('#^(etats|paie)/.*\.pdf$#', array_keys($files)) ?: []);
        self::assertArrayHasKey('etats/journaux-2026.xlsx', $files);
        self::assertArrayHasKey('base/dossier.sqlite', $files);
        self::assertStringContainsString('FICHIERS QUI N’ONT PAS PU ÊTRE PRODUITS', $files['LISEZ-MOI.txt']);
        self::assertStringContainsString('- Journaux 2026 (PDF)', $files['LISEZ-MOI.txt']);
        self::assertStringContainsString('- Livre de paie de janvier 2026 (PDF)', $files['LISEZ-MOI.txt']);
        $client->request('GET', '/d/'.$id.'/take-away');
        self::assertSelectorTextContains('#take-away .px-alert', 'fichiers n’ont pas pu être produits');
    }

    public function testTheArchiveIsThePersonsOwnAndAskedSoManyTimesAnHour(): void
    {
        [$client, $id] = $this->mini();
        $this->askForArchive($client, $id);
        $this->askForArchiveAgain($client, $id, 303);
        self::assertCount(1, $client->getContainer()->get(TakeAwayRepository::class)->findAll(), 'Demandée deux fois, c’est la même.');
        $this->prepareArchives($client);

        // A colleague reads the template too, not the archive of prof.martin.
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $client->request('GET', '/d/'.$id.'/take-away');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href$="archive.zip"]');
        $client->request('GET', '/d/'.$id.'/take-away/archive.zip');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/d/'.$id.'/take-away', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(404);

        // A student does not enter a template.
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        foreach (['', '/archive.zip'] as $page) {
            $client->request('GET', '/d/'.$id.'/take-away'.$page);
            self::assertResponseStatusCodeSame(404);
        }

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        for ($i = 0; $i < 5; ++$i) {
            $this->askForArchiveAgain($client, $id, 303);
            $client->getContainer()->get(Connection::class)->executeStatement("UPDATE dossier_take_away SET state = 'ready'");
            $client->getContainer()->get(EntityManagerInterface::class)->clear();
        }
        $this->askForArchiveAgain($client, $id, 429);
        self::assertSelectorTextContains('main', 'Vous avez demandé 6 archives en une heure.');
    }

    public function testTheScheduledCommandOnlyLaunchesThePreparation(): void
    {
        [$client, $id] = $this->mini();
        $launcher = new class implements TakeAwayLauncher {
            public int $launched = 0;

            public function launch(): void
            {
                ++$this->launched;
            }
        };
        $container = $client->getContainer();
        $locks = $container->get(LockFactory::class);
        $tester = new CommandTester(new AdvanceTakeAwaysCommand($container->get(TakeAwayRepository::class), $locks, $launcher));
        $tester->execute([]);
        self::assertSame(0, $launcher->launched, 'Rien à préparer.');

        $this->askForArchive($client, $id);
        $lock = $locks->createLock(PrepareTakeAwaysCommand::LOCK);
        self::assertTrue($lock->acquire());
        $tester->execute([]);
        self::assertSame(0, $launcher->launched, 'Une préparation est en cours.');
        self::assertStringContainsString('Une autre exécution est en cours.', $this->prepareArchives($client));
        $lock->release();
        $tester->execute([]);
        self::assertSame(1, $launcher->launched);
        self::assertSame(TakeAwayState::Waiting, $this->takeAway($client, $id)->getState(), 'Elle n’a rien préparé elle-même.');
    }

    /** @return array{KernelBrowser, int} the trial case installed in the common library, prof.martin signed in */
    private function mini(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->standInGotenberg($client);
        $container = $client->getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
        $command = new CommandTester(new DemoInstallCommand($container->get(DemoInstaller::class), new MockClock('2026-12-22 10:00'), new DossierCases(\dirname(__DIR__, 3).'/Fixtures/Cases')));
        $command->execute(['--case' => 'mini']);
        $dossier = array_values(array_filter($container->get(DossierRepository::class)->findAll(), static fn (Dossier $dossier): bool => 'Atelier Mésange SARL' === $dossier->getName()))[0] ?? throw new \LogicException('Installed.');
        $id = (int) $dossier->getId();
        $container->get(EntityManagerInterface::class)->clear();
        $this->printed = 0;
        $this->submitLogin($client, 'prof.martin');

        return [$client, $id];
    }

    private function askForArchiveAgain(KernelBrowser $client, int $id, int $status): void
    {
        // The page offers no button while an archive is prepared: the token is the session's.
        $client->request('GET', '/d/'.$id.'/restore-points');
        $crawler = $client->request('GET', '/d/'.$id.'/take-away');
        $field = $crawler->filter('form[action$="/take-away"] input[name="_token"]');
        if (0 === $field->count()) {
            return;
        }
        $client->request('POST', '/d/'.$id.'/take-away', ['_token' => (string) $field->attr('value')]);
        self::assertResponseStatusCodeSame($status);
    }

    private function takeAway(KernelBrowser $client, int $id): TakeAway
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $martin = $entityManager->getRepository(User::class)->findOneBy(['login' => 'prof.martin']) ?? throw new \LogicException('Signed in.');

        return $client->getContainer()->get(TakeAwayRepository::class)->findOneOf($entityManager->find(Dossier::class, $id) ?? throw new \LogicException('Installed.'), $martin) ?? throw new \LogicException('Asked.');
    }

    /** @return list<string> the archives stored for the dossier */
    private function stored(KernelBrowser $client, int $id): array
    {
        $storage = $client->getContainer()->get('documents.storage');
        $paths = [];
        foreach ($storage->listContents('archives/'.$id, true) as $item) {
            if ($item->isFile()) {
                $paths[] = $item->path();
            }
        }

        return $paths;
    }
}
