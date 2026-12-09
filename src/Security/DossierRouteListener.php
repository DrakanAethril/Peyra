<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierKind;
use App\Repository\Dossier\DossierRepository;
use App\Security\Voter\DossierVoter;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\DossierContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Opens the dossier of a route's `{dossier}` (README of the plan, § 8): the dossier is loaded,
 * DossierVoter::VIEW decides - a refusal is the 404 of a page that is not there; a Sage deposit,
 * which nobody changes, and a template a construction installs or checks answer only a reading (GET, HEAD) - and only then is its context entered, so every DossierOwned read of the request is narrowed to it. The controller
 * receives the Dossier as its `dossier` argument.
 *
 * A student's visit is noted (« dernier passage »); when the date moved since their last one, the
 * request carries `dossier_date_moved` and the date chip flashes once (design-ux.md A18). Every
 * person's opening goes to the journal of accesses (step 5.7): a line of the dossier's trail, once a
 * person and half hour (their session remembers when).
 *
 * After the firewall (priority 8): access_control has spoken, the person is known.
 */
final readonly class DossierRouteListener
{
    public const string DATE_MOVED = 'dossier_date_moved';

    /** A visit is noted at most every five minutes, unless the date moved since the last one. */
    private const int VISIT_EVERY_SECONDS = 300;

    /** An opening is written to the journal of accesses at most every half hour for one person. */
    private const int ACCESS_EVERY_SECONDS = 1800;

    public function __construct(
        private DossierRepository $dossiers,
        private Security $security,
        private DossierContext $context,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private AuditTrail $trail,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $params = $request->attributes->get('_route_params');
        if (!\is_array($params) || !\array_key_exists('dossier', $params)) {
            return;
        }
        $id = $params['dossier'];
        $dossier = \is_string($id) && 1 === preg_match('/^[1-9]\d{0,17}$/', $id) ? $this->dossiers->find((int) $id) : null;
        if (!$dossier instanceof Dossier || !$this->security->isGranted(DossierVoter::VIEW, $dossier)) {
            throw new NotFoundHttpException('No such dossier, or not yours to open.');
        }
        // A Sage deposit is read, never written (lot 8): no route of the dossier but a reading
        // answers on it, whatever each controller checks.
        if (DossierKind::SageDeposit === $dossier->getKind() && !$request->isMethodSafe()) {
            throw new NotFoundHttpException('A Sage deposit is read only.');
        }
        // Nor into a template a construction « Avec Claude » installs or checks (step 10.6): Peyra alone writes in it.
        if ($dossier->isBuildReadOnly() && !$request->isMethodSafe()) {
            throw new NotFoundHttpException('A template under construction is read only.');
        }
        $this->context->enter($dossier);
        $request->attributes->set('dossier', $dossier);

        $user = $this->security->getUser();
        // A teacher in a student's account (« Se connecter en tant que ») is not the student's visit:
        // « dernier passage » stays theirs, and the journal of accesses names who really opened it.
        $impersonator = $this->impersonator();
        if ($request->isMethodSafe() && $user instanceof User && $user->isStudent() && null === $impersonator) {
            $this->noteVisit($dossier, $request->attributes);
        }
        if ($request->isMethodSafe() && $user instanceof User && $request->hasSession() && DossierKind::Snapshot !== $dossier->getKind()) {
            $this->noteAccess($dossier, $impersonator ?? $user, $request->getSession(), null === $impersonator ? null : $user);
        }
    }

    private function impersonator(): ?User
    {
        $token = $this->security->getToken();
        $original = $token instanceof SwitchUserToken ? $token->getOriginalToken()->getUser() : null;

        return $original instanceof User ? $original : null;
    }

    private function noteAccess(Dossier $dossier, User $user, SessionInterface $session, ?User $as = null): void
    {
        $key = 'peyra.dossier_opened.'.$dossier->getId();
        $last = $session->get($key);
        $now = $this->clock->now()->getTimestamp();
        if (\is_int($last) && $now - $last < self::ACCESS_EVERY_SECONDS) {
            return;
        }
        $session->set($key, $now);
        $this->trail->inDossier($dossier, AuditAction::DossierOpened, $user, null === $as ? 'Ouverture du dossier' : 'Ouverture du dossier, connecté en tant que '.$as->getDisplayName());
        $this->entityManager->flush();
    }

    private function noteVisit(Dossier $dossier, ParameterBag $attributes): void
    {
        $now = $this->clock->now();
        $last = $dossier->getLastVisitedAt();
        $unseenMove = $dossier->isDateMoveUnseen();
        if ($unseenMove) {
            $attributes->set(self::DATE_MOVED, true);
        }
        if ($unseenMove || null === $last || $now->getTimestamp() - $last->getTimestamp() >= self::VISIT_EVERY_SECONDS) {
            $dossier->visited($now);
            $this->entityManager->flush();
        }
    }
}
