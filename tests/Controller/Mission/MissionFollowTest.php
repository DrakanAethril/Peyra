<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Enum\Document\DocumentType;
use App\Enum\Dossier\DossierKind;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Document\Documents;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le suivi en direct d'une mission (step 2.10): prof.durand distributes a template to Lucas and Manon,
 * gives them a mission; Lucas opens his dossier, which notes his activity; the follow-up shows the
 * class (Lucas en cours, Manon pas commencée), refuses everybody but the distribution's author; a
 * pièce added to the template since is sent to both dossiers (the one copied at the distribution is
 * not received twice); a comment reaches Lucas's mission panel; the dossiers' date moves.
 */
final class MissionFollowTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testATeacherFollowsTheClassSendsAPieceCommentsAndMovesTheDate(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $students = [];
        foreach (['lucas.bernard', 'manon.chevalier'] as $login) {
            $this->submitLogin($client, $login);
            $students[] = (int) $this->account($client, $login)?->getId();
            $this->signOut($client);
        }
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TeacherClass($durand, $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $entityManager->flush();
        $template = $this->savedDossier(DossierKind::Template, null);
        $copied = $this->piece($client, $template, 'FA-0001', $durand);
        $base = '/teacher/library/'.$template->getId().'/distribute';
        $crawler = $client->request('GET', $base.'/summary?'.http_build_query(['class' => $cg1->getId(), 'step' => 1, 'pick' => $students, 'mode' => 'individual']));
        $token = (string) $crawler->filter('form[action="'.$base.'"] input[name="_token"]')->attr('value');
        $launch = (string) $crawler->filter('form[action="'.$base.'"] input[name="launch"]')->attr('value');
        $client->request('POST', $base, ['_token' => $token, 'launch' => $launch, 'class' => $cg1->getId(), 'pick' => $students, 'mode' => 'individual']);
        self::assertResponseStatusCodeSame(303);

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $durand = $entityManager->find(User::class, $durand->getId()) ?? throw new \LogicException('Signed in.');
        $template = $entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('Saved.');
        $distribution = $container->get(DistributionRepository::class)->findOneBy([], ['id' => 'DESC']) ?? throw new \LogicException('Distributed.');
        $dossiers = [];
        foreach ($container->get(DistributionCopyRepository::class)->findByDistribution($distribution) as $copy) {
            $dossiers[$copy->getStudent()?->getLogin() ?? ''] = (int) $copy->getDossier()?->getId();
        }
        self::assertCount(2, array_filter($dossiers));
        $now = new \DateTimeImmutable();
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Mars, les achats', $durand, $now);
        $sheet->setTasks($mission, [['title' => 'Contrôler les factures', 'instruction' => ''], ['title' => 'Valider le brouillard', 'instruction' => '', 'check' => 'drafts']], $durand);
        $assignment = $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now);
        $follow = '/teacher/missions/'.$assignment->getId().'/follow';
        $unforeseen = $this->piece($client, $template, 'FA-0002', $durand);
        $this->signOut($client);

        // Lucas opens his dossier: his activity is noted, the student never reaches the follow-up.
        $this->submitLogin($client, 'lucas.bernard');
        $client->request('GET', '/d/'.$dossiers['lucas.bernard'].'/company');
        self::assertResponseIsSuccessful();
        $progress = $client->getContainer()->get(MissionProgressRepository::class)->findOneBy(['dossier' => $dossiers['lucas.bernard']]);
        self::assertNotNull($progress?->getLastActiveAt(), 'L’activité de l’étudiant est notée.');
        self::assertSame(1, $progress->getDoneCount(), 'Le brouillard vide coche la tâche du dossier.');
        $client->request('GET', $follow);
        self::assertResponseStatusCodeSame(404);
        $this->signOut($client);

        // Another teacher - an administrator included - gets a 404.
        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', $follow);
        self::assertResponseStatusCodeSame(404);
        $this->signOut($client);

        $this->submitLogin($client, 'prof.durand');
        $crawler = $client->request('GET', $follow);
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('main tbody tr')->each(static fn ($row): string => $row->text());
        self::assertCount(2, $rows);
        self::assertStringContainsString('Bernard Lucas', $rows[0]);
        self::assertStringContainsString('En cours', $rows[0]);
        self::assertStringContainsString('Chevalier Manon', $rows[1]);
        self::assertStringContainsString('Pas commencée', $rows[1]);
        self::assertStringContainsString('jamais', $rows[1]);
        self::assertSame('tâche faite sur 2', mb_substr((string) $crawler->filter('main tbody tr')->first()->filter('.px-segments')->attr('aria-label'), 2));
        self::assertSelectorTextContains('main', "Pas commencées\u{a0}· 1");
        $client->request('GET', '/teacher/classes/'.$cg1->getId().'/missions');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Mars, les achats');
        self::assertSelectorExists('main a[href="'.$follow.'"]');
        $token = (string) $crawler->filter('#follow-piece input[name="_token"]')->attr('value');
        self::assertSame(['', (string) $copied, (string) $unforeseen], $crawler->filter('#follow-piece select option')->each(static fn ($option): string => (string) $option->attr('value')));

        // « Envoyer une pièce »: the new pièce reaches both dossiers on their date, the old one none.
        $client->request('POST', $follow.'/piece', ['_token' => $token, 'piece' => (string) $unforeseen]);
        self::assertResponseRedirects($follow, 303);
        $client->request('POST', $follow.'/piece', ['_token' => $token, 'piece' => (string) $copied]);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Reçue par 2 dossiers', $crawler->filter('main')->text());
        self::assertStringContainsString('2 la tenaient déjà', $crawler->filter('main')->text());
        foreach ($dossiers as $id) {
            self::assertSame(['FA-0001', 'FA-0002'], $this->numbers($client, $id));
        }
        $client->request('POST', $follow.'/piece', ['_token' => 'forged', 'piece' => (string) $unforeseen]);
        self::assertResponseStatusCodeSame(404);

        // A comment Lucas reads in his mission's panel.
        $crawler = $client->request('GET', $follow.'/'.$dossiers['lucas.bernard'].'/comment');
        self::assertResponseIsSuccessful();
        $client->request('POST', $follow.'/'.$dossiers['lucas.bernard'].'/comment', ['_token' => $token, 'body' => '']);
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', $follow.'/'.$dossiers['lucas.bernard'].'/comment', ['_token' => $token, 'body' => 'Revois le compte de la facture Faure.']);
        self::assertResponseRedirects($follow, 303);
        $client->request('GET', $follow.'/999999/comment');
        self::assertResponseStatusCodeSame(404);

        // « Avancer la date des dossiers »: both dossiers, through the distribution's own gesture.
        $client->request('POST', $follow.'/date', ['_token' => $token, 'date' => '2026-03-31']);
        $client->followRedirect();
        self::assertSelectorTextContains('.px-statusbar', '2 dossiers datés au 31/03/2026');
        $this->signOut($client);

        $this->submitLogin($client, 'lucas.bernard');
        $crawler = $client->request('GET', '/d/'.$dossiers['lucas.bernard'].'/company');
        self::assertStringContainsString('1 commentaire de l’enseignant', $crawler->filter('.px-mission')->text());
        self::assertStringContainsString('Revois le compte de la facture Faure.', $crawler->filter('#mission-panel')->text());
    }

    /** A pièce to process in the template, with its file; its id. */
    private function piece(KernelBrowser $client, Dossier $template, string $number, User $author): int
    {
        $container = $client->getContainer();
        $key = $container->get(DossierFiles::class)->storeContents((int) $template->getId(), Documents::CATEGORY, 'pdf', '%PDF-1.4 '.$number);
        $document = new Document($template, DocumentType::PurchaseInvoice, $key, strtolower($number).'.pdf', 'application/pdf', new \DateTimeImmutable('2026-03-15'), $author);
        $document->read(DocumentType::PurchaseInvoice, null, $number, new \DateTimeImmutable('2026-03-10'), null, null, [], null, null, null);
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($document);
        $entityManager->flush();

        return (int) $document->getId();
    }

    /** @return list<string> the numbers of a dossier's pièces, every one */
    private function numbers(KernelBrowser $client, int $dossierId): array
    {
        $container = $client->getContainer();
        $dossier = $container->get(EntityManagerInterface::class)->find(Dossier::class, $dossierId) ?? throw new \LogicException('Made.');
        $numbers = $container->get(DossierContext::class)->within($dossier, static fn (): array => array_map(static fn (Document $document): string => (string) $document->getNumber(), $container->get(DocumentRepository::class)->findAllInDossier($dossier)));
        sort($numbers);

        return $numbers;
    }
}
