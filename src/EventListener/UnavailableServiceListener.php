<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Shared\Pdf\PdfRenderingFailed;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * A service the application leans on is down (step 7.5): Gotenberg for a PDF, the storage of the
 * dossiers' files. The person is told which, and that nothing they saved is lost - the page answers
 * 503, not the generic error -; the operator is told at error level, as for any failure. Saving
 * never depends on either: a pièce's file is written before its row, a PDF is only ever read.
 */
final readonly class UnavailableServiceListener
{
    public function __construct(private Environment $twig, private LoggerInterface $logger)
    {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function onException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $what = match (true) {
            $exception instanceof PdfRenderingFailed => 'pdf',
            $exception instanceof FilesystemException => 'storage',
            default => null,
        };
        if (null === $what) {
            return;
        }
        $this->logger->error('{service} unavailable: {message}', ['service' => $what, 'message' => $exception->getMessage(), 'exception' => $exception]);
        $event->setResponse(new Response($this->twig->render('shared/unavailable.html.twig', ['what' => $what]), Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '30']));
    }
}
