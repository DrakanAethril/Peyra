<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\SocialFiling;
use App\Service\Dossier\DossierContext;
use App\Tests\Support\PaysLuciePerrin;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The events reported on the simulated social portal (lot 13, step 13.2), through HTTP: ines.morel's dossier on Sunday
 * 15/03/2026, one employee, Lucie Perrin (S010), without an address (A07 on every filing). Her leave starts on Monday
 * 09/03: the last day worked is Sunday 08/03.
 */
final class SocialEventScreensTest extends WebTestCase
{
    use PaysLuciePerrin;

    private const string LEAVE = '/payroll/social-portal/sick-leave';
    private const array RIGHT = ['employee' => 'S010', 'firstDay' => '2026-03-09', 'lastWorkedOn' => '2026-03-08', 'expectedEnd' => '2026-03-20', 'noticedOn' => '2026-03-09'];

    public function testASickLeaveIsReportedReplacedThenCutShort(): void
    {
        [$client, $dossier] = $this->school();
        $list = $this->url($dossier, '/payroll/declarations/events');
        $client->request('GET', $list);
        self::assertSelectorTextContains('main', 'Aucun signalement.');

        // A date missing is said under its field; nothing is proposed, nothing kept.
        $form = $client->request('GET', $this->url($dossier, self::LEAVE))->filter('#event-form')->form();
        self::assertSame('', $form->get('lastWorkedOn')->getValue());
        $client->submit($form, ['employee' => 'S010', 'firstDay' => '2026-03-09']);
        self::assertSelectorTextContains('#lastWorkedOn_error', 'Indiquez le dernier jour travaillé.');
        self::assertStringNotContainsString('08/03/2026', (string) $client->getResponse()->getContent());
        self::assertSame('', $client->getCrawler()->filter('input[name="lastWorkedOn"]')->attr('value'), 'Still nothing proposed.');

        $crawler = $this->review($client, $dossier, self::RIGHT);
        self::assertSelectorTextContains('.px-portal', 'Simulation : rien n’est transmis');
        self::assertStringContainsString('Échéance16/03/2026', str_replace(' ', '', $this->words($crawler->filter('.px-portal dl.px-facts')->text())));
        $deposit = $crawler->filter('form.px-confirmbar')->form();
        $client->submit($deposit);
        $first = $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001');
        self::assertResponseRedirects($first, 303);
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Signalement reçu le 15/03/2026 et accepté sous le n° DSN-2026-000001.');
        self::assertSelectorTextContains('main', 'A07 Non bloquante');
        $client->request('GET', $first.'/receipt.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');

        // Two clicks: one filing.
        $client->submit($deposit);
        self::assertResponseRedirects($first);
        self::assertCount(1, $this->filings($client, $dossier));

        // Another leave over it is refused at every level, by its number; its own correction is offered what was typed.
        $this->review($client, $dossier, ['firstDay' => '2026-03-12', 'lastWorkedOn' => '2026-03-11'] + self::RIGHT);
        self::assertSelectorTextContains('main', 'est déjà signalé pour Perrin Lucie (DSN-2026-000001)');
        self::assertCount(0, $client->getCrawler()->filter('form.px-confirmbar'));
        $client->click($client->request('GET', $first)->selectLink('Annule et remplace')->link());
        $again = $client->getCrawler()->filter('#event-form')->form();
        self::assertSame('2026-03-08', $again->get('lastWorkedOn')->getValue());
        $client->submit($again, ['expectedEnd' => '2026-03-25']);
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Il annule et remplace DSN-2026-000001.');
        $client->request('GET', $first);
        self::assertSelectorTextContains('main', 'Remplacé par DSN-2026-000002');

        // A return: before the end planned, and once it has happened.
        $return = $this->url($dossier, '/payroll/social-portal/return/DSN-2026-000002');
        $this->sql($client, "UPDATE dossier SET dossier_date = '2026-03-26' WHERE id = ?", $dossier);
        $client->request('GET', $return.'?review=1&returnOn=2026-03-27');
        self::assertSelectorTextContains('#returnOn_error', 'n’a pas encore eu lieu');
        $client->request('GET', $return.'?review=1&returnOn=2026-03-26');
        self::assertSelectorTextContains('main', 'Une reprise à la date prévue ne se signale pas');
        self::assertCount(0, $client->getCrawler()->filter('form.px-confirmbar'));
        $client->request('GET', $return.'?review=1&returnOn=2026-03-24');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        self::assertResponseRedirects($this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000003'));

        // A leave replaced has no return of its own any more; the list says it all.
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/return/DSN-2026-000001'));
        self::assertSelectorTextContains('main', 'Aucun arrêt de travail accepté pour Lucie Perrin : signalez d’abord l’arrêt.');
        $table = $this->words($client->request('GET', $list)->filter('table')->text());
        self::assertStringContainsString('Remplacé par DSN-2026-000002', $table);
        self::assertStringContainsString('Reprise anticipée Perrin Lucie le 24/03/2026', $table);

        // The payslip knows nothing of it: the student types the absence, and the DSN says the difference.
        $this->validatePayslip($client, $dossier);
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/monthly/2026-03'));
        self::assertSelectorTextContains('main', 'A03 Non bloquante · Les dates d’absence de Perrin Lucie diffèrent entre le bulletin et le signalement.');
        self::assertSelectorTextContains('main', 'Événements repris des signalements');
    }

    /** @return iterable<string, array{string, bool, bool, bool}> the level, found before, « Corriger », the rule */
    public static function levels(): iterable
    {
        yield 'guided' => ['guided', true, true, true];
        yield 'blocking' => ['blocking', true, true, false];
        yield 'warnings' => ['warnings', false, true, false];
        yield 'none' => ['none', false, false, false];
    }

    /** The trap - Friday for a leave that starts on a Monday - and a blocking anomaly, at each level; no page gives the date expected. */
    #[DataProvider('levels')]
    public function testTheLastDayWorkedAtEachLevel(string $level, bool $previewed, bool $links, bool $explains): void
    {
        [$client, $dossier] = $this->school();
        $client->getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE user_account SET assistance_level = ? WHERE id = (SELECT owner_id FROM dossier WHERE id = ?)', [$level, $dossier->getId()]);
        $client->getContainer()->get(EntityManagerInterface::class)->clear();
        $motive = 'A06 Non bloquante · Le dernier jour travaillé ne correspond pas au début de l’arrêt.';

        $typed = ['lastWorkedOn' => '2026-03-06'] + self::RIGHT;
        $pages = [$client->request('GET', $this->url($dossier, self::LEAVE))->html()];
        $crawler = $this->review($client, $dossier, $typed);
        $pages[] = $crawler->html();
        self::assertSame($previewed, str_contains($this->words($crawler->filter('main')->text()), $motive));
        $client->submit($crawler->filter('form.px-confirmbar')->form());
        $crawler = $client->followRedirect();
        $pages[] = $crawler->html();
        $faults = $crawler->filter('.px-portal__faults');
        self::assertStringContainsString($motive, $this->words($faults->text()));
        self::assertSame($links, $faults->filter('a[href*="sick-leave"]')->count() > 0);
        self::assertSame($explains, str_contains($faults->text(), 'même un jour férié'));
        foreach ($pages as $page) {
            self::assertStringNotContainsString('08/03/2026', $page, 'Never the date expected.');
            self::assertStringNotContainsString('2026-03-08', $page);
        }

        // Blocking: stopped and nothing kept at G and B, rejected and kept at A and 0, the filing in force standing.
        $blocked = ['filing' => 'DSN-2026-000001', 'expectedEnd' => '2026-03-02'] + $typed;
        $crawler = $this->review($client, $dossier, $blocked);
        self::assertCount($previewed ? 0 : 1, $crawler->filter('form.px-confirmbar'));
        $client->request('POST', $this->url($dossier, self::LEAVE), $blocked + ['latest' => 'DSN-2026-000001', '_token' => $this->token($client, $dossier)]);
        if ($previewed) {
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('main', 'Rien n’a été enregistré.');
            self::assertCount(1, $this->filings($client, $dossier));

            return;
        }
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Signalement rejeté le 15/03/2026');
        self::assertSelectorTextContains('main', 'R08 Bloquante · La fin prévue précède le dernier jour travaillé.');
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000002/receipt.pdf'));
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001'));
        self::assertSelectorTextNotContains('main', 'Remplacé par');
    }

    /** An end of contract waits for the exit recorded, then for the last payslip; its card says where it stands. */
    public function testAnEndOfContract(): void
    {
        [$client, $dossier] = $this->school();
        $end = $this->url($dossier, '/payroll/social-portal/contract-end');
        $client->submit($client->request('GET', $end)->filter('#event-form')->form(), ['employee' => 'S010']);
        self::assertSelectorTextContains('main', 'La sortie de Lucie Perrin n’est pas enregistrée');
        self::assertCount(0, $client->getCrawler()->filter('#event-form'));

        $this->sql($client, "UPDATE employee SET exit_reason = 'trial_period', exit_notified_on = '2026-03-10', exit_on = '2026-03-20' WHERE dossier_id = ?", $dossier);
        $client->request('GET', $end.'?employee=S010');
        self::assertSelectorTextContains('main', 'Le contrat de Lucie Perrin court encore à la date du dossier');
        $exit = $this->url($dossier, '/payroll/employees/S010/exit');
        $client->request('GET', $exit);
        self::assertSelectorTextContains('main', 'À faire après le dernier jour du contrat, au plus tard le 27/03/2026.');
        self::assertCount(0, $client->getCrawler()->selectLink('Signaler la fin de contrat'));

        $this->sql($client, "UPDATE employee SET exit_on = '2026-03-13' WHERE dossier_id = ?", $dossier);
        $client->request('GET', $end.'?employee=S010');
        self::assertSelectorTextContains('main', 'Validez d’abord le dernier bulletin de Lucie Perrin, de mars 2026');
        $client->request('GET', $this->url($dossier, '/payroll/declarations/events'));
        self::assertSelectorTextContains('main', 'Sortie enregistrée · Perrin Lucie');
        self::assertSelectorTextNotContains('main', 'retard');

        $this->validatePayslip($client, $dossier);
        $client->request('GET', $exit);
        self::assertSelectorTextContains('main', 'Signalez la fin de contrat pour obtenir l’attestation.');
        $client->click($client->request('GET', $exit)->selectLink('Signaler la fin de contrat')->link());
        $form = $client->getCrawler()->filter('#event-form')->form();
        self::assertSame('', $form->get('lastWorkedOn')->getValue());
        $client->submit($form, ['lastWorkedOn' => '2026-03-14']);
        self::assertSelectorTextContains('#lastWorkedOn_error', 'Ce jour suit la fin du contrat.');
        self::assertSelectorTextContains('#endedBy_error', 'Indiquez qui rompt le contrat.');
        $client->submit($client->getCrawler()->filter('#event-form')->form(), ['lastWorkedOn' => '2026-03-13', 'endedBy' => 'employee']);
        self::assertSelectorTextContains('main', '035 · Fin de période d’essai à l’initiative du salarié');
        self::assertSelectorTextContains('main', 'A08 Non bloquante · Le salaire de février 2026 n’est pas déclaré');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Signalement reçu le 15/03/2026');

        $client->request('GET', $this->url($dossier, '/payroll/declarations/events'));
        self::assertSelectorTextNotContains('main', 'Sortie enregistrée');
        $client->request('GET', $exit);
        self::assertSelectorTextContains('main', 'Fait le 15/03/2026, sous le n° DSN-2026-000001.');
        self::assertSelectorTextContains('main', 'Simulation pédagogique, sans valeur.');
        $attestation = $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001/attestation.pdf');
        self::assertSame($attestation, $client->getCrawler()->selectLink('Attestation (PDF)')->attr('href'));
        $client->request('GET', $attestation);
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString('attestation-france-travail-s010', (string) $client->getResponse()->headers->get('Content-Disposition'));
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001'));
        self::assertSelectorTextContains('main', 'Simulation pédagogique, sans valeur.');

        // A replacement has its own; the one replaced keeps hers, marked.
        $client->submit($client->request('GET', $end.'?employee=S010&filing=DSN-2026-000001&review=1&lastWorkedOn=2026-03-13&endedBy=employee')->filter('form.px-confirmbar')->form());
        $second = $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000002/attestation.pdf');
        $client->request('GET', $second);
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $client->request('GET', $attestation);
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $client->request('GET', $this->url($dossier, '/payroll/declarations/events'));
        self::assertSame(1, substr_count($this->words($client->getCrawler()->filter('table')->text()), 'Attestation (PDF) remplacée'));
        self::assertCount(2, $client->getCrawler()->filter('table a[href$="/attestation.pdf"]'));
        $client->request('GET', $exit);
        self::assertSame($second, $client->getCrawler()->selectLink('Attestation (PDF)')->attr('href'));
        $this->sql($client, "UPDATE employee SET exit_on = '2026-03-12' WHERE dossier_id = ?", $dossier);
        $client->request('GET', $exit);
        self::assertSelectorTextContains('main', 'La sortie enregistrée a changé depuis le signalement.');

        // An accepted filing names her: her matricule stays.
        $fiche = $client->request('GET', $this->url($dossier, '/payroll/employees/S010'));
        $client->submit($fiche->filter('form:has(input[name="registrationNumber"])')->form(), ['registrationNumber' => 'S099']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Le matricule S010 est déclaré dans la DSN-2026-000001 : il ne change plus.');
    }

    public function testNobodyElseReportsNorReads(): void
    {
        [$client, $dossier] = $this->school();
        $client->submit($this->review($client, $dossier, self::RIGHT)->filter('form.px-confirmbar')->form());
        $client->request('POST', $this->url($dossier, self::LEAVE), self::RIGHT + ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404, 'Without the page’s token.');
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/return/DSN-2026-000009'));
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $this->url($dossier, '/payroll/social-portal/filings/DSN-2026-000001/attestation.pdf'));
        self::assertResponseStatusCodeSame(404, 'A sick leave has no attestation.');

        $this->signOut($client);
        $this->submitLogin($client, 'lucas.bernard');
        foreach (['/payroll/declarations/events', self::LEAVE, '/payroll/social-portal/contract-end', '/payroll/social-portal/return/DSN-2026-000001', '/payroll/social-portal/filings/DSN-2026-000001', '/payroll/social-portal/filings/DSN-2026-000001/attestation.pdf'] as $page) {
            $client->request('GET', $this->url($dossier, $page));
            self::assertResponseStatusCodeSame(404, $page);
        }
        $client->request('POST', $this->url($dossier, self::LEAVE), self::RIGHT + ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $this->filings($client, $dossier));
    }

    /** The delay's value not installed yet: every screen stands, and the deposit says why it does not leave. */
    public function testAMissingDelayIsSaid(): void
    {
        [$client, $dossier] = $this->school();
        $deposit = $this->review($client, $dossier, self::RIGHT)->filter('form.px-confirmbar')->form();
        $this->sql($client, "UPDATE employee SET exit_reason = 'resignation', exit_notified_on = '2026-03-02', exit_on = '2026-03-13' WHERE dossier_id = ?", $dossier);
        $this->validatePayslip($client, $dossier);
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        self::assertGreaterThan(0, $entityManager->getConnection()->executeStatement("DELETE FROM regulatory_value WHERE value_key = 'social.dsn.event_due_days'"));
        $entityManager->clear();

        foreach (['/payroll/declarations/events', '/payroll/declarations?month=2026-03', '/payroll/social-portal/monthly/2026-03', self::LEAVE, '/payroll/social-portal/contract-end?employee=S010', '/payroll/employees/S010/exit'] as $page) {
            $client->request('GET', $this->url($dossier, $page));
            self::assertResponseIsSuccessful($page);
        }
        $this->review($client, $dossier, self::RIGHT);
        self::assertSelectorTextContains('main', 'une valeur réglementaire manque');
        $client->submit($deposit);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Rien n’a été déposé. Le signalement ne s’établit pas');
        self::assertSame([], $this->filings($client, $dossier));
    }

    /** @param array<string, string> $typed */
    private function review(KernelBrowser $client, Dossier $dossier, array $typed): Crawler
    {
        $crawler = $client->request('GET', $this->url($dossier, self::LEAVE), ['review' => '1'] + $typed);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function token(KernelBrowser $client, Dossier $dossier): string
    {
        return (string) $this->review($client, $dossier, ['filing' => 'DSN-2026-000001'] + self::RIGHT)->filter('form.px-confirmbar input[name="_token"]')->attr('value');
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
        $theirs = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('It exists.');

        return $client->getContainer()->get(DossierContext::class)->within($theirs, static fn (): array => $entityManager->getRepository(SocialFiling::class)->findBy(['dossier' => $dossier->getId()], ['id' => 'ASC']));
    }
}
