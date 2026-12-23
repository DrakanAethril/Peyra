<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Dossier\Dossier;
use App\Repository\Mission\MissionPreparationRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * While a dossier waits for its mission or is being prepared for it (step 12.4), it shows its waiting page and nothing
 * else, whoever opens it: a page asked for is sent there, any other request answers 409 - as during a return to a
 * restore point (RestorationInProgressListener). An exam candidate keeps the exam's own waiting page (ExamGate).
 */
final readonly class MissionPreparationListener
{
    /** The routes a dossier answers meanwhile. */
    public const array WAITING_ROUTES = ['app_dossier_preparing', 'app_dossier_preparing_state', ...ExamGate::EXAM_ROUTES];

    public function __construct(private MissionPreparationRepository $preparations, private UrlGeneratorInterface $urls)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 3)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $dossier = $request->attributes->get('dossier');
        if (!$dossier instanceof Dossier || $dossier->isTemplate() || \in_array($request->attributes->get('_route'), self::WAITING_ROUTES, true)) {
            return;
        }
        if (null === $this->preparations->findPendingFor($dossier)) {
            return;
        }
        $wantsPage = $request->isMethod('GET') && !$request->headers->has('Turbo-Frame') && !$request->isXmlHttpRequest()
            && str_contains((string) $request->headers->get('Accept', 'text/html'), 'text/html');
        $event->setResponse($wantsPage
            ? new RedirectResponse($this->urls->generate('app_dossier_preparing', ['dossier' => $dossier->getId()]))
            : new Response('Le dossier est en préparation pour sa mission : patientez un instant.', Response::HTTP_CONFLICT, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }
}
