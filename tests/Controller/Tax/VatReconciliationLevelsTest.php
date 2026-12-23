<?php

declare(strict_types=1);

namespace App\Tests\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The cadrage of the CA3 through HTTP, by level and by person (step 11.2b), in a company on receipts.
 * February 2026 of ines.morel: 3 117,00 billed, its VAT waiting; 2 346,00 collected on an invoice of January
 * (VAT 469,20). The right return: A1 = 2 346, line 08 = 2 346 / 469. The wrong one: 2 000 / 400, a gap of
 * 346,00 on the turnover and 69,20 on the VAT.
 */
final class VatReconciliationLevelsTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    private const string CA3 = '/tax/vat/2026-02-01/ca3';
    private const array RIGHT = ['base_A1' => '2346', 'base_08' => '2346', 'tax_08' => '469'];
    private const array WRONG = ['base_A1' => '2000', 'base_08' => '2000', 'tax_08' => '400'];

    /** « Contrôles bloquants »: the right return is prepared; the wrong one is refused, with no figure to copy. */
    public function testBlockingControlsLetARightReturnThrough(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Blocking);
        $this->post($client, $dossier, 'prepare', self::WRONG);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Le cadrage avec la comptabilité montre 2 écarts.');
        $this->assertHidden($client);

        $this->post($client, $dossier, 'prepare', self::RIGHT);
        self::assertResponseRedirects($this->url($dossier, self::CA3));
        $client->followRedirect();
        self::assertSelectorTextContains('main', '4 contrôles · aucun écart');
        self::assertSelectorTextContains('main', 'ramenés aux encaissements');
        self::assertSelectorTextContains('main', "Encaissé, TVA devenue exigible (445710) : 2\u{202F}346,00 €");
    }

    /** What the books alone cannot settle is listed beside the entry (step 12.2): no gap, nothing refused; nothing at « Aucune ». */
    public function testADoubtIsListedAndRefusesNothing(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Blocking);
        $client->getContainer()->get(DossierContext::class)->enter($dossier);
        $rejected = $this->entry($dossier, 'BQ', '2026-02-25', 'REJ-0001', ['411000/C0019 D 2815.20', '512000 C 2815.20'], true);
        $client->getContainer()->get(DossierContext::class)->leave();

        $this->post($client, $dossier, 'prepare', self::RIGHT);
        self::assertResponseRedirects($this->url($dossier, self::CA3));
        $client->followRedirect();
        self::assertSelectorTextContains('main', '4 contrôles · aucun écart');
        self::assertSelectorTextContains('main', 'ce n’est pas un écart, et la déclaration se prépare');
        self::assertSelectorTextContains('main', 'la TVA revient du 445710 au 445800');
        $client->click($client->getCrawler()->selectLink('REJ-0001')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/'.$rejected->getId(), $client->getRequest()->getPathInfo());

        $this->changeLevel($client, AssistanceLevel::None);
        $client->request('GET', $this->url($dossier, self::CA3));
        self::assertSelectorTextNotContains('main', 'À vérifier');
    }

    /** January leaves a credit: where to carry it is said from « Avertissements » up, never at « Aucune » (step 12.2). */
    public function testTheCreditToCarryIsNotSaidWithoutAssistance(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::None);
        $january = $this->url($dossier, '/tax/vat/2026-01-01/ca3');
        $crawler = $client->request('GET', $january);
        $client->request('POST', $january, ['_token' => (string) $crawler->filter('#vat-ca3 input[name="_token"]')->attr('value'), 'action' => 'prepare', 'tax_20' => '100']);
        self::assertResponseRedirects($january);
        $client->request('GET', $this->url($dossier, self::CA3));
        self::assertSelectorTextNotContains('main', 'crédit à reporter');

        $this->changeLevel($client, AssistanceLevel::Warnings);
        $client->request('GET', $this->url($dossier, self::CA3));
        self::assertSelectorTextContains('main', 'laisse un crédit à reporter');
    }

    /** « Avertissements »: the wrong return is prepared all the same; no page of the return gives the figure back. */
    public function testWarningsSayWhereToLookWithoutTheFigure(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Warnings);
        $this->post($client, $dossier, 'prepare', self::WRONG);
        self::assertResponseRedirects($this->url($dossier, self::CA3));
        $client->followRedirect();
        self::assertSelectorTextContains('main', '4 contrôles · 2 écarts');
        self::assertSelectorTextContains('main', 'Votre déclaration ne suit pas les écritures du mois');
        self::assertSelectorTextContains('main', 'la TVA qui attend au 445800');
        $this->assertHidden($client);

        $client->request('GET', $this->url($dossier, '/tax/vat/2026-02-01/liquidation'));
        self::assertSelectorTextContains('main', 'au-delà de l’arrondi à l’euro');
        $this->assertHidden($client);
        $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-02-01'));
        self::assertResponseIsSuccessful();
        $this->assertHidden($client);
        $client->request('GET', $this->url($dossier, '/tax/vat/2026-02-01/lines/08'));
        self::assertResponseStatusCodeSame(404);
    }

    /** At « Aucune », no cadrage at all, and the liquidation keeps the figure to itself. */
    public function testNoAssistanceShowsNoReconciliation(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::None);
        $this->post($client, $dossier, 'prepare', self::WRONG);
        $client->followRedirect();
        self::assertSelectorTextNotContains('main', 'Cadrage avec la comptabilité');
        $this->assertHidden($client);
        $client->request('GET', $this->url($dossier, '/tax/vat/2026-02-01/liquidation'));
        $this->assertHidden($client);
    }

    /** « Guidé »: the return is the tool's, its figures are on screen. */
    public function testGuidedShowsTheFigures(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Guided);
        $this->post($client, $dossier, 'prepare', []);
        self::assertResponseRedirects($this->url($dossier, self::CA3));
        $client->followRedirect();
        self::assertSelectorTextContains('main', '4 contrôles · aucun écart');
        self::assertSelectorTextContains('main', "2\u{202F}346,00");
    }

    /** The teacher reads the books, the gap and its bridge on the student's return; connected as the student, what the student reads. */
    public function testTheTeacherKeepsEverything(): void
    {
        [$client, $dossier, $ines] = $this->school(AssistanceLevel::Warnings);
        $this->post($client, $dossier, 'prepare', self::WRONG);
        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', $this->url($dossier, self::CA3));
        self::assertSelectorTextContains('main', 'Calcul de l’outil');
        self::assertSelectorTextContains('main', "2\u{202F}346,00");
        self::assertSelectorTextContains('main', 'Déclaration différente du calcul depuis les écritures : 346,00 €.');
        self::assertSelectorTextContains('main', "Facturé, TVA en attente d’encaissement (445800) : −\u{00A0}3\u{202F}117,00 €");
        $client->request('GET', $this->url($dossier, '/tax/vat/2026-02-01/liquidation'));
        self::assertSelectorTextContains('main', '69,20 €');

        $crawler = $client->request('GET', '/teacher/students/'.$ines->getId());
        $client->submit($crawler->filter('form[action="/teacher/impersonate"]')->form());
        while ($client->getResponse()->isRedirection()) {
            $client->followRedirect();
        }
        self::assertSelectorExists('.px-contextbar--impersonation');
        $client->request('GET', $this->url($dossier, self::CA3));
        self::assertSelectorTextContains('main', '2 écarts');
        $this->assertHidden($client);
    }

    private function changeLevel(KernelBrowser $client, AssistanceLevel $level): void
    {
        $this->account($client, 'ines.morel')?->setAssistanceLevel($level);
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /** Neither what the books hold, nor the exact gap, anywhere in the page. */
    private function assertHidden(KernelBrowser $client): void
    {
        $page = str_replace(["\u{202F}", "\u{00A0}", '&nbsp;'], ' ', (string) $client->getResponse()->getContent());
        foreach (['2 346', '469,20', '469', '346,00', '69,20', '3 117'] as $figure) {
            self::assertDoesNotMatchRegularExpression('/(?<![\d#\/-])'.preg_quote($figure, '/').'(?!\d)/', strip_tags($page), $figure);
        }
    }

    /** @param array<string, string> $fields */
    private function post(KernelBrowser $client, Dossier $dossier, string $action, array $fields): void
    {
        $crawler = $client->request('GET', $this->url($dossier, self::CA3));
        self::assertResponseIsSuccessful();
        $client->request('POST', $this->url($dossier, self::CA3), ['_token' => (string) $crawler->filter('#vat-ca3 input[name="_token"]')->attr('value'), 'action' => $action] + $fields);
    }

    /** @return array{KernelBrowser, Dossier, User} the client signed in as ines.morel at a level, her dossier with its books, her account */
    private function school(AssistanceLevel $level): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $client->getContainer()->get(SchoolClasses::class)->addTeacher($cg1, $martin, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        \assert($ines instanceof User && $year instanceof SchoolYear);
        $ines->setAssistanceLevel($level);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $this->installPlan($dossier);
        $this->prepareLedger($dossier);
        $this->entry($dossier, 'VTE', '2026-01-10', 'FV-0001', ['411000/C0019 D 2815.20', '706000 C 2346.00', '445800 C 469.20'], true);
        $this->entry($dossier, 'VTE', '2026-02-15', 'FV-0002', ['411000/C0019 D 3740.40', '706000 C 3117.00', '445800 C 623.40'], true);
        $this->entry($dossier, 'BQ', '2026-02-20', 'BQ-0001', ['512000 D 2815.20', '411000/C0019 C 2815.20', '445800 D 469.20', '445710 C 469.20'], true);
        $client->getContainer()->get(DossierContext::class)->leave();

        return [$client, $dossier, $ines];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
