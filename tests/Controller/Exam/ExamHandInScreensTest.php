<?php

declare(strict_types=1);

namespace App\Tests\Controller\Exam;

use App\Entity\Accounting\Journal;
use App\Entity\Banking\BankStatement;
use App\Enum\Accounting\JournalType;
use App\Enum\Exam\ExamProduction;
use App\Service\Dossier\DossierContext;
use App\Service\Exam\ExamHandIn;
use App\Service\Exam\ExamProductions;
use App\Service\Shared\Money;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Tests\Support\PreparesExam;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * The productions and the hand-in of an exam (lot 6, step 6.1e): « Productions à imprimer » offers nothing
 * before the candidate's end and the expected PDFs after it, for the candidate and the author alone; the
 * hand-in PDF (cover, productions, SQL queries) is made on request for a candidate whose time is over,
 * against the stack's Gotenberg; the candidate's name and the exam's title head the PDFs of an exam
 * dossier and no other.
 */
final class ExamHandInScreensTest extends WebTestCase
{
    use PreparesExam;

    private const array PRODUCTIONS = ['journals', 'trial_balance', 'aged_balance', 'payslips', 'payroll_register', 'fixed_assets', 'sql_queries'];

    public function testTheProductionsAreOfferedOnceTheTimeIsOverToTheCandidateAndTheAuthorAlone(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(productions: self::PRODUCTIONS);
        $dossier = (int) $candidate->getDossier()?->getId();
        $page = '/d/'.$dossier.'/exam/productions';
        [$session, $candidate] = $this->startExam($client, $session, $candidate);

        // While her time runs: nothing offered, said so.
        $this->examAs($client, 'ines.morel');
        $client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'L’épreuve n’est pas terminée');
        self::assertSelectorNotExists('main a[href$=".pdf"]');

        $this->submitExam($client, $session, $candidate);
        $crawler = $client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main a[href^="/d/'.$dossier.'/accounting/editions/journals.pdf"]'));
        self::assertCount(1, $crawler->filter('main a[href^="/d/'.$dossier.'/accounting/editions/trial-balance.pdf"]'));
        self::assertCount(1, $crawler->filter('main a[href^="/d/'.$dossier.'/accounting/editions/aged-balance.pdf"]:not([href*="kind="])'));
        self::assertCount(1, $crawler->filter('main a[href*="aged-balance.pdf?kind=supplier"]'));
        self::assertCount(1, $crawler->filter('main a[href^="/d/'.$dossier.'/payroll/editions/book.pdf"]'));
        self::assertCount(1, $crawler->filter('main a[href^="/d/'.$dossier.'/assets/statement.pdf"]'));
        self::assertSelectorNotExists('main a[href*="general-ledger"]');
        self::assertSelectorTextContains('main', 'Aucune requête enregistrée');
        self::assertSelectorExists('main a[href$="/closing/fec/download"]');
        // The ribbon of the frozen dossier leads to it.
        $client->request('GET', '/d/'.$dossier);
        self::assertSelectorExists('a[href="'.$page.'"]');

        $this->examAs($client, 'prof.durand');
        $client->request('GET', $page);
        self::assertResponseIsSuccessful();

        foreach (['lucas.bernard', 'prof.martin'] as $other) {
            $this->examAs($client, $other);
            $client->request('GET', $page);
            self::assertResponseStatusCodeSame(404, $other);
        }
    }

    public function testTheHandInIsAPdfOfItsAuthorForACandidateWhoseTimeIsOver(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(productions: self::PRODUCTIONS);
        $url = '/teacher/exams/'.$session->getId().'/candidates/'.$candidate->getId().'/rendu.pdf';
        [$session, $candidate] = $this->startExam($client, $session, $candidate);

        // Her time runs: no hand-in yet.
        $this->examAs($client, 'prof.durand');
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        $this->submitExam($client, $session, $candidate);
        $client->request('GET', '/teacher/exams/'.$session->getId().'/after');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Inès Morel');
        self::assertSelectorTextContains('main', 'Rendu à');
        self::assertSelectorExists('main a[href="'.$url.'"]');
        // Lucas never started: no hand-in for him.
        self::assertCount(1, $client->getCrawler()->filter('main a[href$="/rendu.pdf"]'));

        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString('rendu-', (string) $client->getResponse()->headers->get('Content-Disposition'));
        $pdf = (string) $client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $pdf);
        // The cover, one page for each production and the saved queries' page, at least.
        self::assertGreaterThanOrEqual(5, $client->getContainer()->get(PdfRenderer::class)->pageCount($pdf));

        foreach (['ines.morel', 'lucas.bernard', 'prof.martin'] as $other) {
            $this->examAs($client, $other);
            $client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $other);
        }
    }

    public function testNothingIsProducedForACandidateWhoNeverStartedAndTheNamesAreRead(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(productions: ['journals']);
        $this->examAs($client, 'prof.durand');
        $client->request('GET', '/teacher/exams/'.$session->getId().'/candidates/'.$candidate->getId().'/rendu.pdf');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('rendu-controle-des-achats-ines-morel.pdf', ExamHandIn::fileName($candidate));
    }

    public function testTheProductionsAreTheDossiersOwnPdfs(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(productions: self::PRODUCTIONS);
        $container = $client->getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        [$session, $candidate] = $this->reloadExam($client, (int) $session->getId());
        $groups = $container->get(ExamProductions::class)->of($session, $candidate->getDossier() ?? throw new \LogicException('Made.'));

        self::assertSame(
            [ExamProduction::Journals, ExamProduction::TrialBalance, ExamProduction::AgedBalance, ExamProduction::Payslips, ExamProduction::PayrollRegister, ExamProduction::FixedAssets, ExamProduction::SqlQueries],
            array_map(static fn ($group): ExamProduction => $group->production, $groups),
        );
        self::assertCount(2, $groups[2]->links);
        self::assertSame([], $groups[3]->links);
        self::assertSame([], $groups[6]->queries);
    }

    public function testAReconciliationStatementIsNamedByItsJournalWhenTheDossierWasNotLoaded(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(productions: ['bank_reconciliation']);
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $dossier = $candidate->getDossier() ?? throw new \LogicException('Made.');
        $label = $container->get(DossierContext::class)->within($dossier, function () use ($entityManager, $dossier): string {
            $journal = new Journal($dossier, 'BQT', 'Banque de test', JournalType::Bank, null);
            $entityManager->persist($journal);
            $statement = new BankStatement($dossier, $journal, 901, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31'), Money::zero(), new \DateTimeImmutable('2026-04-01'), 'test');
            $statement->reconcile(new \DateTimeImmutable('2026-04-02'));
            $entityManager->persist($statement);
            $entityManager->flush();

            return $journal->getLabel();
        });

        // The hand-in reads the journal of a statement through a proxy: it must be read inside the dossier's context.
        [$session, $candidate] = $this->reloadExam($client, (int) $session->getId());
        $groups = $container->get(ExamProductions::class)->of($session, $candidate->getDossier() ?? throw new \LogicException('Made.'));

        self::assertCount(1, $groups[0]->links);
        self::assertStringContainsString($label.' n° 901', $groups[0]->links[0]->label);
    }

    public function testAnExamDossiersPdfsNameTheCandidateAndTheExamAndNoOtherDoes(): void
    {
        [$client, $session, $candidate] = $this->prepareExam();
        $container = $client->getContainer();
        $twig = $container->get(Environment::class);
        $stack = $container->get(RequestStack::class);
        $report = $twig->createTemplate('{% extends "doc/_report.html.twig" %}{% block content %}x{% endblock %}');
        $paper = $twig->createTemplate('{% extends "doc/_document.html.twig" %}{% block body %}x{% endblock %}');
        $header = ['company' => 'Menuiserie Vasseur', 'title' => 'Balance', 'fiscalYear' => 'Exercice 2026', 'period' => null, 'dossierDate' => new \DateTimeImmutable('2026-03-31'), 'student' => null];
        // « Inès Morel · Contrôle des achats », as CSS content escapes it.
        $named = 'In\E8 s\20 Morel\20 \B7 \20 Contr\F4 le\20 des\20 achats';

        $asked = static function (string $dossier) use ($stack): void {
            while (null !== $stack->pop()) {
            }
            $request = new Request();
            $request->attributes->set('_route_params', ['dossier' => $dossier]);
            $stack->push($request);
        };

        $asked((string) $candidate->getDossier()?->getId());
        self::assertStringContainsString($named, $report->render(['pdf' => true, 'report_header' => $header]));
        self::assertStringContainsString($named, $paper->render(['pdf' => true]));
        // On screen, in the preview: nothing.
        self::assertStringNotContainsString($named, $report->render(['report_header' => $header]));

        $asked('9999999');
        self::assertStringNotContainsString('Morel', $report->render(['pdf' => true, 'report_header' => $header]));
        self::assertStringNotContainsString('Morel', $paper->render(['pdf' => true]));
    }
}
