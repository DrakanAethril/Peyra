<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Identity\User;
use App\Service\Exam\ExamLocks;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The confinement of an exam (lot 6, step 6.1c): a student whose time runs - or is held by a suspension -
 * reaches their exam dossier (`/d/{dossier}/…`) and nothing else. Any other page (« Mes dossiers », another
 * dossier, the aide-mémoire, any screen outside the dossier) takes them back to their exam dossier's
 * dashboard; any other request answers 404. Signing out is the firewall's, before this listener. Before
 * their start and after their end, nothing is confined. It holds inside Peyra only: it locks neither the
 * browser nor the computer.
 *
 * Runs after the firewall (the person) and before DossierRouteListener (another dossier is never opened).
 */
final readonly class ExamConfinement
{
    /** What the browser fetches beside the pages, never a screen: assets, the debug toolbar, the liveness probe. */
    private const string OUTSIDE = '#^/(assets|_wdt|_profiler|health)(/|$)#';

    public function __construct(private ExamLocks $exams, private Security $security, private ClockInterface $clock, private UrlGeneratorInterface $urls)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        // The path first: asking the user of a lazy firewall opens the session, which a probe must not do.
        $request = $event->getRequest();
        $path = $request->getPathInfo();
        if (1 === preg_match(self::OUTSIDE, $path)) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isStudent()) {
            return;
        }
        $lock = $this->exams->underWayFor($user, $this->clock->now());
        $dossierId = $lock?->candidate->getDossier()?->getId();
        if (null === $dossierId || self::inDossier($path, $dossierId)) {
            return;
        }
        $wantsPage = $request->isMethod('GET') && !$request->headers->has('Turbo-Frame') && !$request->isXmlHttpRequest()
            && str_contains((string) $request->headers->get('Accept', 'text/html'), 'text/html');
        if (!$wantsPage) {
            throw new NotFoundHttpException('Outside the exam dossier.');
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_dossier_dashboard', ['dossier' => $dossierId])));
    }

    /** Whether the address is one of the dossier's (`/d/12`, `/d/12/…`, never `/d/123`). */
    public static function inDossier(string $path, int $dossierId): bool
    {
        return 1 === preg_match('#^/d/'.$dossierId.'(/|$)#', $path);
    }
}
