<?php

declare(strict_types=1);

namespace App\Tests\Controller\Exam;

use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An exam's time through the screens (lot 6, step 6.1b): the candidate waits on a page that shows
 * neither the statement nor the dossier; the teacher gives the start from the sheet; the candidate works
 * with the subject in place of the mission and the time left in the top bar, while the teacher's writes
 * are refused; « Rendre mon travail » freezes the dossier - its ribbon, every write refused with a
 * sentence; « Mes dossiers » says where the exam stands.
 */
final class ExamTimeScreensTest extends WebTestCase
{
    use SavesDossiers;
    use BuildsSchool;
    use SignsIn;

    private const string STATEMENT = 'Contrôlez les cinq factures d’achat d’avril, puis enregistrez-les.';

    public function testFromTheWaitingPageToTheFrozenDossier(): void
    {
        [$client, $session, $dossierId] = $this->exam();

        // Before the start: the candidate is led to the waiting page, which does not show the statement.
        $this->as($client, 'ines.morel');
        $client->request('GET', '/d/'.$dossierId);
        self::assertResponseRedirects('/d/'.$dossierId.'/exam');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'L’épreuve commencera au signal de votre enseignant.');
        self::assertSelectorTextContains('main', "2\u{00A0}h, plus 40\u{00A0}min de temps majoré");
        self::assertSelectorTextContains('main', 'calculatrice');
        self::assertStringNotContainsString(self::STATEMENT, (string) $client->getResponse()->getContent());
        $client->request('POST', '/d/'.$dossierId.'/date', ['date' => '2026-05-01']);
        self::assertResponseStatusCodeSame(409);
        $client->request('GET', '/d/'.$dossierId.'/exam/state');
        self::assertSame('waiting', $this->json($client)['state']);
        $client->request('GET', '/dossiers');
        self::assertSelectorTextContains('main', 'Épreuve · en attente du signal');

        // The teacher gives the start from the sheet (the confirmation bar's form).
        $this->as($client, 'prof.durand');
        $crawler = $client->request('GET', '/teacher/exams/'.$session->getId());
        self::assertSelectorTextContains('main', 'Démarrer l’épreuve');
        self::assertSelectorTextContains('main', "2\u{00A0}h\u{00A0}40");
        $client->submit($crawler->filter('form[action="/teacher/exams/'.$session->getId().'/start"]')->form());
        self::assertResponseRedirects('/teacher/exams/'.$session->getId());
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'fin à');
        // Under way, the teacher reads the dossier and writes nothing.
        $client->request('GET', '/d/'.$dossierId);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/d/'.$dossierId.'/date', ['date' => '2026-05-01']);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('seul le candidat travaille', (string) $client->getResponse()->getContent());

        // The candidate: the subject in place of the mission, the time left beside the date.
        $this->as($client, 'ines.morel');
        $client->request('GET', '/d/'.$dossierId.'/exam');
        self::assertResponseRedirects('/d/'.$dossierId.'?subject=1');
        $crawler = $client->request('GET', '/d/'.$dossierId.'?subject=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.px-shell--exam');
        self::assertSelectorTextContains('.px-topbar', "Épreuve · 2\u{00A0}h\u{00A0}40 restantes");
        self::assertSelectorTextContains('#mission-panel', self::STATEMENT);
        self::assertSelectorExists('#mission-panel[data-drawer-open-value="true"]');
        $state = (function () use ($client, $dossierId): array {
            $client->request('GET', '/d/'.$dossierId.'/exam/state');

            return $this->json($client);
        })();
        self::assertSame('running', $state['state']);
        self::assertSame(160, $state['grantedMinutes']);
        // Confined to her exam dossier while her time runs (step 6.1c): « Mes dossiers » leads back to it.
        $client->request('GET', '/dossiers');
        self::assertResponseRedirects('/d/'.$dossierId);

        // « Rendre mon travail »: the dossier is frozen.
        $client->submit($crawler->filter('form[action="/d/'.$dossierId.'/exam/submit"]')->form());
        self::assertResponseRedirects('/d/'.$dossierId);
        $client->followRedirect();
        self::assertSelectorTextContains('.px-contextbar', 'terminée le');
        self::assertSelectorTextContains('.px-contextbar', 'dossier figé');
        self::assertSelectorNotExists('.px-shell--exam');
        $client->request('POST', '/d/'.$dossierId.'/date', ['date' => '2026-05-01']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('Épreuve terminée : le dossier est figé.', $client->getResponse()->getContent());
        $client->request('GET', '/dossiers');
        self::assertSelectorTextContains('main', 'Épreuve · terminée');

        // The teacher reads the frozen dossier, with the way back to the exam.
        $this->as($client, 'prof.durand');
        $client->request('GET', '/d/'.$dossierId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.px-contextbar', 'Revenir à l’épreuve');
        $client->request('GET', '/teacher/exams/'.$session->getId());
        self::assertSelectorTextContains('main', 'rendu à');
    }

    /** @return array{KernelBrowser, ExamSession, int} */
    private function exam(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->as($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);
        $this->as($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand');
        \assert($durand instanceof User);
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $ines = $entityManager->find(User::class, $ines->getId()) ?? throw new \LogicException('Signed in.');
        $ines->setExtraTimePercent(33);
        $entityManager->flush();
        $template = $this->savedDossier(DossierKind::Template, null);
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Contrôle des achats', $durand, new \DateTimeImmutable('2026-11-28'));
        $sheet->describe($mission, 'Contrôle des achats', self::STATEMENT, ['accounting'], $durand);
        $class = $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.');
        $now = new \DateTimeImmutable();
        $choices = new ExamChoices((int) $mission->getId(), 'mock', '', '120', $now->modify('+3 days')->format('Y-m-d'), '14:00', null, [], 'none', 'let_enter', 'calculatrice', []);
        $session = $container->get(ExamSessions::class)->prepare(ExamPlan::of($class, [$ines], $mission, $durand, $choices, $now), $durand, $now, bin2hex(random_bytes(16)));
        foreach ($container->get(DistributionCopyRepository::class)->findPendingIds($session->getDistribution()) as $id) {
            $container->get(DistributionRunner::class)->make($id, $now);
        }
        $entityManager->clear();
        $session = $entityManager->find(ExamSession::class, $session->getId()) ?? throw new \LogicException('Prepared.');
        $candidate = $container->get(ExamCandidateRepository::class)->findBySession($session)[0];

        return [$client, $session, (int) $candidate->getDossier()?->getId()];
    }

    private function as(KernelBrowser $client, string $login): void
    {
        $this->signOut($client);
        $this->submitLogin($client, $login);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        \assert(\is_array($data));

        /* @var array<string, mixed> */
        return $data;
    }
}
