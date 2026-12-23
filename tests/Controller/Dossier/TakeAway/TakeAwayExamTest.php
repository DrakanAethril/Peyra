<?php

declare(strict_types=1);

namespace App\Tests\Controller\Dossier\TakeAway;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\TakeAway;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Dossier\TakeAwayRepository;
use App\Service\Dossier\TakeAway\TakeAwayAccess;
use App\Service\Exam\ExamLocks;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\PreparesExam;
use App\Tests\Support\TakesAway;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Emporter le dossier » and an exam (step 6.4, rule 3): until their own end, the candidate neither prepares nor
 * downloads - not even the archive they had before, nor another dossier's -, asked at the screen, at the reading and
 * at the download; the teacher does. Once it is over, the candidate takes their frozen dossier away, and asking writes nothing in it.
 */
final class TakeAwayExamTest extends WebTestCase
{
    use PreparesExam;
    use TakesAway;

    public function testACandidateTakesNothingAwayBeforeTheirEnd(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(ledger: true);
        $id = (int) $candidate->getDossier()?->getId();
        $this->hadAnArchive($client, $id);
        [$session, $candidate] = $this->startExam($client, $session, null);

        $this->examAs($client, 'ines.morel');
        $crawler = $client->request('GET', '/d/'.$id.'/take-away');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', TakeAwayAccess::EXAM);
        self::assertSelectorNotExists('a[href$="archive.zip"]');
        self::assertCount(0, $crawler->filter('form[action$="/take-away"]'));
        $client->request('GET', '/d/'.$id.'/take-away/archive.zip');
        self::assertResponseStatusCodeSame(404);

        // Any dossier of hers, while her time runs; an archive asked for just before is refused when it is read.
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $ines = $entityManager->getRepository(User::class)->findOneBy(['login' => 'ines.morel']) ?? throw new \LogicException('Signed in.');
        $other = $this->savedDossier(DossierKind::Student, $ines);
        $container->get(ExamLocks::class)->reset();
        self::assertSame(TakeAwayAccess::EXAM, $container->get(TakeAwayAccess::class)->refusal($other, $ines, new \DateTimeImmutable()));
        $container->get(Connection::class)->executeStatement("UPDATE dossier_take_away SET state = 'waiting' WHERE dossier_id = ?", [$id]);
        $this->prepareArchives($client);
        self::assertSame(TakeAwayAccess::EXAM, $container->get(Connection::class)->fetchOne('SELECT failure FROM dossier_take_away WHERE dossier_id = ?', [$id]));

        // Her teacher takes the dossier as it stands.
        $this->examAs($client, 'prof.durand');
        $this->askForArchive($client, $id);

        // Once handed in, it is hers to take: the dossier is frozen, and the asking adds no line to it.
        $this->submitExam($client, $session, $candidate);
        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/d/'.$id.'/take-away');
        $lines = $this->lines($client, $id);
        $this->askForArchive($client, $id);
        self::assertSame($lines, $this->lines($client, $id));
        $client->request('GET', '/d/'.$id.'/take-away/archive.zip');
        self::assertResponseIsSuccessful('L’archive d’avant l’épreuve se télécharge de nouveau.');
    }

    /** The archive Inès made before the exam. */
    private function hadAnArchive(KernelBrowser $client, int $id): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $dossier = $entityManager->find(Dossier::class, $id) ?? throw new \LogicException('Prepared.');
        $ines = $entityManager->getRepository(User::class)->findOneBy(['login' => 'ines.morel']) ?? throw new \LogicException('Signed in.');
        $at = new \DateTimeImmutable('2026-12-01 10:00');
        $takeAway = new TakeAway($dossier, $ines, $at);
        $entityManager->persist($takeAway);
        $entityManager->flush();
        $path = (string) tempnam(sys_get_temp_dir(), 'peyra-test-');
        file_put_contents($path, 'PK');
        $key = $container->get(DossierFiles::class)->storeArchive($id, $path);
        unlink($path);
        self::assertTrue($container->get(TakeAwayRepository::class)->finish((int) $takeAway->getId(), $takeAway->getToken(), $key, 2, $at, $at, $at, 0));
        $entityManager->clear();
    }

    /** How many lines the dossier's trail holds. */
    private function lines(KernelBrowser $client, int $id): int
    {
        $count = $client->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM audit_event WHERE dossier_id = ?', [$id]);

        return is_numeric($count) ? (int) $count : -1;
    }
}
