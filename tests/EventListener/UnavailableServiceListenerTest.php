<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\UnavailableServiceListener;
use App\Service\Shared\Pdf\PdfRenderingFailed;
use League\Flysystem\UnableToWriteFile;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Gotenberg or the storage down (step 7.5): a 503 that names the service and says nothing saved is
 * lost; any other failure is left to the error page.
 */
final class UnavailableServiceListenerTest extends KernelTestCase
{
    public function testAPdfThatCannotBeMadeSaysSo(): void
    {
        $event = $this->event(new PdfRenderingFailed('Gotenberg failed.'));
        self::getContainer()->get(UnavailableServiceListener::class)->onException($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertStringContainsString('Le document n’a pas pu être produit', (string) $event->getResponse()->getContent());
        self::assertStringContainsString('Vos saisies ne sont pas touchées', (string) $event->getResponse()->getContent());
    }

    public function testAStorageThatDoesNotAnswerSaysSo(): void
    {
        $event = $this->event(UnableToWriteFile::atLocation('dossiers/1/x.pdf', 'disk full'));
        self::getContainer()->get(UnavailableServiceListener::class)->onException($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertStringContainsString('Les fichiers du dossier sont indisponibles', (string) $event->getResponse()->getContent());
    }

    public function testAnyOtherFailureIsLeftToTheErrorPage(): void
    {
        $event = $this->event(new \RuntimeException('Something else.'));
        self::getContainer()->get(UnavailableServiceListener::class)->onException($event);

        self::assertNull($event->getResponse());
    }

    private function event(\Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(self::bootKernel(), Request::create('/d/1/accounting/editions/general-ledger.pdf'), HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
