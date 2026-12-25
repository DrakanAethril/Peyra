<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\Dossier\Dossier;
use App\EventListener\DeletedDossierListener;
use App\Repository\Dossier\DossierRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityNotFoundException;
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

    public function testAFailureThatIsNotTheDatabasesIsLeft(): void
    {
        self::assertNotInstanceOf(NotFoundHttpException::class, $this->answered($this->goneDossier(), new \LogicException('A bug.')));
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
