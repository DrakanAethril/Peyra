<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Audit\AuditEvent;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierMember;
use App\Entity\Dossier\DossierShare;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\SocialFiling;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\DossierProfile;
use App\Service\Dossier\DossierContext;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Tests\Support\PaysLuciePerrin;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The DSN of March 2026 filed on the simulated social portal (lot 13, step 13.1), through HTTP: ines.morel's dossier on
 * 15/03/2026, one employee, Lucie Perrin, whose fiche has no address (A07) and the DSN due on 15/04/2026.
 */
final class SocialFilingScreensTest extends WebTestCase
{
    use PaysLuciePerrin;

    private const string SIMULATION = 'Simulation : rien n’est transmis';

    public function testADsnIsFiledReplacedAndKeepsWhatItSaid(): void
    {
        [$client, $dossier] = $this->school();
        $page = $this->url($dossier, '/payroll/social-portal/monthly/2026-03');
        $this->validatePayslip($client, $dossier);

        $client->request('GET', $this->url($dossier, '/payroll/declarations'));
        self::assertSelectorTextContains('main', 'Non déposée');
        self::assertSelectorTextNotContains('main', 'retard');
        $crawler = $client->request('GET', $page);
        self::assertSelectorTextContains('.px-portal', self::SIMULATION);
        self::assertStringNotContainsString('http', implode(' ', $crawler->filter('.px-portal a, .px-portal form')->each(static fn ($node): string => (string) ($node->attr('href') ?? $node->attr('action')))), 'No address outside Peyra.');
        $client->submit($crawler->filter('form.px-confirmbar')->form());
        $first = $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001');
        self::assertResponseRedirects($first, 303);
        $client->followRedirect();
        self::assertSelectorTextContains('.px-portal', self::SIMULATION);
        self::assertSelectorTextContains('main', 'DSN reçue le 15/03/2026 et acceptée sous le n° DSN-2026-000001.');
        self::assertSelectorTextContains('main', 'A07 Non bloquante · Adresse incomplète : Perrin Lucie.');
        $client->request('GET', $first.'/receipt.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');

        // The fiche changes: the filing keeps what it declared, the screen says what changed.
        $before = $this->filings($client, $dossier)[0]->getContent();
        $this->sql($client, "UPDATE employee SET nir = '294067511200199' WHERE dossier_id = ?", $dossier);
        self::assertSame($before, $this->filings($client, $dossier)[0]->getContent());
        self::assertSame('294067511200100', $this->filings($client, $dossier)[0]->getMonthlyContent()->individuals[0]->nir);
        self::assertStringNotContainsString('"id"', (string) json_encode($before));
        $client->request('GET', $this->url($dossier, '/payroll/declarations?month=2026-03'));
        self::assertSelectorTextContains('main', '1 fiche de salarié a changé depuis le dépôt : Perrin Lucie. La DSN déposée reste celle du 15/03/2026 tant qu’elle n’est pas remplacée.');

        // Replaced, whole; the first one says by which.
        $this->sql($client, "UPDATE dossier SET dossier_date = '2026-04-14' WHERE id = ?", $dossier);
        $client->submit($client->request('GET', $page)->filter('form.px-confirmbar')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Elle annule et remplace DSN-2026-000001.');
        $client->request('GET', $first);
        self::assertSelectorTextContains('main', 'Remplacé par DSN-2026-000002, déposé le 14/04/2026 : ce dépôt ne vaut plus.');
        [, $second] = $this->filings($client, $dossier);
        self::assertSame(['DSN-2026-000001', 1, '294067511200199'], [$second->getReplacesNumber(), $second->getSequence(), $second->getMonthlyContent()->individuals[0]->nir], 'The rank starts again with the civil month of the deposit.');

        // On the due date nothing is replaced any more, whatever is posted; the filings are still read.
        $token = $client->request('GET', $page)->filter('form.px-confirmbar input[name="_token"]')->attr('value');
        $this->sql($client, "UPDATE dossier SET dossier_date = '2026-04-15' WHERE id = ?", $dossier);
        self::assertCount(0, $client->request('GET', $page)->filter('form.px-confirmbar'));
        $client->request('POST', $page, ['_token' => $token, 'latest' => 'DSN-2026-000002']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Rien n’a été déposé. L’échéance est aujourd’hui');
        self::assertCount(2, $this->filings($client, $dossier));
        $client->request('GET', $this->url($dossier, '/payroll/declarations'));
        self::assertSelectorTextContains('main', 'Remplacé par DSN-2026-000002');

        $this->within($client, $dossier, function () use ($client, $dossier): void {
            $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
            self::assertCount(2, $entityManager->getRepository(AuditEvent::class)->findBy(['dossierId' => $dossier->getId(), 'action' => AuditAction::SocialFilingAccepted]));
            // The payslip cancelled, the employee is still in the filings.
            $entityManager->getConnection()->executeStatement('DELETE FROM monthly_payslip WHERE dossier_id = ?', [$dossier->getId()]);
            $entityManager->clear();
            $employee = $entityManager->getRepository(Employee::class)->findOneBy(['dossier' => $dossier->getId()]) ?? throw new \LogicException('Lucie Perrin.');
            self::assertStringContainsString('DSN-2026-000001', (string) $client->getContainer()->get(EmployeeSheet::class)->deletionRefusal($employee));
        });
        // Their month is still listed without a payslip left, and the filing still opens.
        $client->request('GET', $this->url($dossier, '/payroll/declarations?month=2026-03'));
        self::assertSelectorTextContains('main', 'DSN-2026-000002');
        $client->request('GET', $first);
        self::assertResponseIsSuccessful();
    }

    /** Two clicks, or two tabs opened before the deposit: one filing, and the second is shown it. */
    public function testASecondClickShowsTheFilingMade(): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $page = $this->url($dossier, '/payroll/social-portal/monthly/2026-03');
        $form = $client->request('GET', $page)->filter('form.px-confirmbar')->form();
        $client->submit($form);
        $client->submit($form);
        self::assertResponseRedirects($this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001'));
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Cette DSN était déjà déposée : voici son dépôt.');
        self::assertCount(1, $this->filings($client, $dossier));
    }

    /** @return iterable<string, array{string, bool, bool, bool}> the level, found before, « Corriger », the rule */
    public static function levels(): iterable
    {
        yield 'guided' => ['guided', true, true, true];
        yield 'blocking' => ['blocking', true, true, false];
        yield 'warnings' => ['warnings', false, true, false];
        yield 'none' => ['none', false, false, false];
    }

    /** A NIR missing: at G and B the portal's page stops it and nothing is kept; at A and 0 it leaves and comes back rejected. */
    #[DataProvider('levels')]
    public function testABlockingAnomalyAtEachLevel(string $level, bool $previewed, bool $links, bool $explains): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $page = $this->url($dossier, '/payroll/social-portal/monthly/2026-03');
        $token = $client->request('GET', $page)->filter('form.px-confirmbar input[name="_token"]')->attr('value');
        $this->sql($client, 'UPDATE employee SET nir = NULL WHERE dossier_id = ?', $dossier);
        $client->getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE user_account SET assistance_level = ? WHERE id = (SELECT owner_id FROM dossier WHERE id = ?)', [$level, $dossier->getId()]);
        $client->getContainer()->get(EntityManagerInterface::class)->clear();

        $motive = 'R01 Bloquante · Numéro de sécurité sociale absent : Perrin Lucie.';
        $crawler = $client->request('GET', $page);
        self::assertSame($previewed, str_contains($this->words($crawler->filter('main')->text()), $motive));
        self::assertCount($previewed ? 0 : 1, $crawler->filter('form.px-confirmbar'), 'The anomaly shown takes the button’s place.');
        self::assertSame($previewed, str_contains($this->words($client->request('GET', $this->url($dossier, '/payroll/declarations'))->filter('main')->text()), $motive));

        $client->request('POST', $page, ['_token' => $token, 'latest' => '']);
        if ($previewed) {
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('main', 'Rien n’a été enregistré.');
            self::assertSame([], $this->filings($client, $dossier));
        } else {
            $filing = $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001');
            self::assertResponseRedirects($filing);
            $client->followRedirect();
            self::assertSelectorTextContains('main', 'DSN rejetée le 15/03/2026');
            self::assertFalse($this->filings($client, $dossier)[0]->isAccepted());
            $client->request('GET', $filing.'/receipt.pdf');
            self::assertResponseStatusCodeSame(404, 'A rejection has no acknowledgement.');
            $client->request('GET', $filing);
        }
        $faults = $client->getCrawler()->filter('.px-portal__faults');
        self::assertStringContainsString($motive, $this->words($faults->text()));
        self::assertSame($links, $faults->filter('a[href$="/payroll/employees/S010"]')->count() > 0);
        self::assertSame($explains, $faults->filter('small')->count() > 0);
        self::assertDoesNotMatchRegularExpression('/\d{13}/', $faults->text(), 'Never the number expected.');
    }

    /** The filings of a dossier are its student's and their teacher's: a classmate finds nothing. */
    public function testNobodyElseFilesNorReads(): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $page = $this->url($dossier, '/payroll/social-portal/monthly/2026-03');
        $client->submit($client->request('GET', $page)->filter('form.px-confirmbar')->form());
        $client->request('POST', $page, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404, 'Without the page’s token.');
        foreach (['/payroll/social-portal/monthly/2026-13', '/payroll/social-portal/filings/DSN-2026-000009', '/payroll/social-portal/filings/DSN-2026-000009/receipt.pdf'] as $unknown) {
            $client->request('GET', $this->url($dossier, $unknown));
            self::assertResponseStatusCodeSame(404, $unknown);
        }

        $this->signOut($client);
        $this->submitLogin($client, 'lucas.bernard');
        $client->request('GET', $page);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $page, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        foreach (['', '/receipt.pdf'] as $end) {
            $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001'.$end));
            self::assertResponseStatusCodeSame(404);
        }
        self::assertCount(1, $this->filings($client, $dossier));

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001'));
        self::assertResponseIsSuccessful();
    }

    /** A dossier one only reads - a template shared for reading - shows the month and offers no deposit. */
    public function testADossierReadOnlyIsNotFiled(): void
    {
        [$client] = $this->school();
        $this->signOut($client);
        $this->submitLogin($client, 'prof.durand');
        $martin = $this->account($client, 'prof.martin');
        $durand = $this->account($client, 'prof.durand');
        \assert($martin instanceof User && $durand instanceof User);
        $template = $this->savedDossier(DossierKind::Template, $martin);
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new DossierShare($template, $durand, false, new \DateTimeImmutable('2026-11-28')));
        $entityManager->flush();
        $page = $this->url($template, '/payroll/social-portal/monthly/2026-03');
        $crawler = $client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form.px-confirmbar'));
        $client->request('POST', $page, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    /** In a group, the profile « Comptable fournisseurs » has no payroll: no portal either. */
    public function testAProfileWithoutPayrollHasNoPortal(): void
    {
        [$client, $dossier] = $this->school();
        $ines = $this->account($client, 'ines.morel') ?? throw new \LogicException('Signed in.');
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $group = $this->savedDossier(DossierKind::Group, null, $dossier->getSchoolYear());
        $entityManager->persist(new DossierMember($group, $ines, new \DateTimeImmutable('2026-11-28')));
        $entityManager->flush();
        foreach ([[null, 200], [DossierProfile::SupplierAccountant, 404], [DossierProfile::PayrollManager, 200]] as [$profile, $status]) {
            $entityManager->getConnection()->executeStatement('UPDATE dossier_member SET profile = ? WHERE dossier_id = ?', [$profile?->value, $group->getId()]);
            $entityManager->clear();
            $client->request('GET', $this->url($group, '/payroll/social-portal/monthly/2026-03'));
            self::assertSame($status, $client->getResponse()->getStatusCode(), $profile->value ?? 'no profile');
        }
    }

    /** The due date's value not installed yet: every screen says it, none falls. */
    public function testAMissingRegulatoryValueIsSaid(): void
    {
        [$client, $dossier] = $this->school();
        $this->validatePayslip($client, $dossier);
        $page = $this->url($dossier, '/payroll/social-portal/monthly/2026-03');
        $form = $client->request('GET', $page)->filter('form.px-confirmbar')->form();
        $client->submit($form);
        $connection = $client->getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertGreaterThan(0, $connection->executeStatement("DELETE FROM regulatory_value WHERE value_key LIKE 'social.dsn.due_day%'"));
        $client->getContainer()->get(EntityManagerInterface::class)->clear();

        foreach ([$page, $this->url($dossier, '/payroll/declarations')] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextContains('main', 'une valeur réglementaire manque');
        }
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Rien n’a été déposé. La DSN ne s’établit pas');
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'acceptée sous le n° DSN-2026-000001');
    }

    private function words(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function sql(KernelBrowser $client, string $statement, Dossier $dossier): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        self::assertSame(1, (int) $entityManager->getConnection()->executeStatement($statement, [$dossier->getId()]));
        $entityManager->clear();
    }

    /** @return list<SocialFiling> oldest first */
    private function filings(KernelBrowser $client, Dossier $dossier): array
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $this->within($client, $dossier, static fn (): array => $entityManager->getRepository(SocialFiling::class)->findBy(['dossier' => $dossier->getId()], ['id' => 'ASC']));
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function within(KernelBrowser $client, Dossier $dossier, callable $read): mixed
    {
        return $client->getContainer()->get(DossierContext::class)->within($dossier, $read);
    }
}
