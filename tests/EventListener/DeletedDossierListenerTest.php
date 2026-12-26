<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\EventListener\DeletedDossierListener;
use App\Repository\Dossier\DossierRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** A request at work in a dossier somebody deletes answers a 404 (step 14.R); any other failure stays what it is. */
final class DeletedDossierListenerTest extends KernelTestCase
{
    public function testAWriteInADossierGoneMeanwhileAnswersAPageThatIsNotThere(): void
    {
        $exception = $this->answered($this->goneDossier(), $this->brokenKey());

        self::assertInstanceOf(NotFoundHttpException::class, $exception);
    }

    public function testAPageBeingDrawnFromItDoesToo(): void
    {
        self::assertInstanceOf(NotFoundHttpException::class, $this->answered($this->goneDossier(), new \RuntimeException('Drawing.', 0, new EntityNotFoundException())));
    }

    public function testTheSameFailureInADossierStillThereIsLeft(): void
    {
        $dossier = self::getContainer()->get(DossierRepository::class)->findCommonTemplates()[0];

        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answered($dossier, $this->brokenKey()));
    }

    /** The request deletes it, then fails: undone, the dossier is still there and the failure is the one to tell. */
    public function testTheFailureOfARequestThatDeletedItselfWhatIsStillThereIsLeft(): void
    {
        $dossier = self::getContainer()->get(DossierRepository::class)->findCommonTemplates()[0];
        $connection = self::getContainer()->get(Connection::class);
        $connection->beginTransaction();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $connection->delete('dossier', ['id' => $dossier->getId()]);
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answered($dossier, new EntityNotFoundException()), 'Its transaction left open.');
        self::assertFalse($connection->isTransactionActive());

        $forgotten = clone $dossier;
        new \ReflectionProperty(Dossier::class, 'id')->setValue($forgotten, null); // what Doctrine does of an entity it deleted
        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answered($forgotten, $this->brokenKey()));
    }

    public function testAFailureThatIsNotTheDatabasesIsLeft(): void
    {
        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answered($this->goneDossier(), new \LogicException('A bug.')));
    }

    /** @return iterable<string, array{string}> the pages of what goes with a distribution, without a dossier in their address (step 15.2) */
    public static function pages(): iterable
    {
        yield 'distribution' => ['/teacher/library/distributions/%d/date'];
        yield 'mission' => ['/teacher/library/missions/%d'];
        yield 'mission donnée' => ['/teacher/missions/%d/follow'];
        yield 'épreuve' => ['/teacher/exams/%d/settings'];
    }

    #[DataProvider('pages')]
    public function testAWriteFromThePageOfWhatIsGoneMeanwhileDoesToo(string $page): void
    {
        self::assertInstanceOf(NotFoundHttpException::class, $this->answeredOn(\sprintf($page, 2147483000), $this->brokenKey()));
    }

    public function testTheSameFailureOnThePageOfWhatIsStillThereIsLeft(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $mission = new Mission(self::getContainer()->get(DossierRepository::class)->findCommonTemplates()[0], null, 'Janvier', [], AssistanceLevel::Warnings, AccountingBehaviour::LetEnter, new \DateTimeImmutable('2026-12-26'));
        $manager->persist($mission);
        $manager->flush();

        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answeredOn('/teacher/library/missions/'.$mission->getId(), $this->brokenKey()));
        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answeredOn('/teacher/library/missions', $this->brokenKey()));
        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answeredOn('/teacher/classes/2147483000', $this->brokenKey()));
    }

    private function answeredOn(string $path, \Throwable $failure): \Throwable
    {
        $event = new ExceptionEvent(self::$kernel ?? self::bootKernel(), Request::create($path, 'POST'), HttpKernelInterface::MAIN_REQUEST, $failure);
        self::getContainer()->get(DeletedDossierListener::class)->onException($event);

        return $event->getThrowable();
    }

    private function answered(Dossier $dossier, \Throwable $failure): \Throwable
    {
        $request = Request::create('/d/1/accounting/accounts/new', 'POST');
        $request->attributes->set('dossier', $dossier);
        $event = new ExceptionEvent(self::$kernel ?? self::bootKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $failure);
        self::getContainer()->get(DeletedDossierListener::class)->onException($event);

        return $event->getThrowable();
    }

    private function goneDossier(): Dossier
    {
        $dossier = self::getContainer()->get(DossierRepository::class)->findCommonTemplates()[0];
        $gone = clone $dossier;
        new \ReflectionProperty(Dossier::class, 'id')->setValue($gone, 2147483000);

        return $gone;
    }

    private function brokenKey(): \Throwable
    {
        try {
            self::getContainer()->get(Connection::class)->executeStatement('INSERT INTO exam_event (session_id) VALUES (NULL)');
        } catch (\Throwable $failure) {
            return $failure;
        }
        self::fail('The base took it.');
    }
}
