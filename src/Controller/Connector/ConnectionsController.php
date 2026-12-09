<?php

declare(strict_types=1);

namespace App\Controller\Connector;

use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use App\Security\Voter\ConnectorGrantVoter;
use App\Service\Connector\ConnectorConnections;
use App\Service\Connector\ConnectorPasswordRefused;
use App\Service\Connector\ConnectorPasswords;
use App\Service\Connector\ConnectorSetting;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * « Connexions à Claude » (conception § 17.7.1 and § 17.7.8), in the teacher's avatar menu: the
 * connector password - choose, change, remove, each of the last two closing every connection - and
 * the teacher's live connections with « Révoquer ».
 *
 * A page that does not exist (404) for a teacher the setting closes the connector to, and during a
 * « Se connecter en tant que » session: nobody chooses a password for somebody else. A password
 * chosen from the consent screen (OAuthAuthorizeController::RETURN_SESSION_KEY) sends the teacher
 * back to the authorisation request they left.
 */
#[Route('/teacher/connector')]
final class ConnectionsController extends AbstractController
{
    #[Route('', name: 'app_connector_connections', methods: ['GET'])]
    public function index(ConnectorPasswords $passwords, ConnectorSetting $setting, ConnectorConnections $connections, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($setting, $me);

        return $this->page($passwords, $connections, $clock, $me);
    }

    #[Route('/password', name: 'app_connector_password', methods: ['POST'])]
    public function password(Request $request, ConnectorPasswords $passwords, ConnectorSetting $setting, ConnectorConnections $connections, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($setting, $me);
        $this->checkToken($request, 'connector-password');
        $password = $request->request->getString('password');
        $confirmation = $request->request->getString('password_confirmation');
        $existed = null !== $passwords->find($me);

        try {
            if ($password !== $confirmation) {
                throw new ConnectorPasswordRefused('Les deux saisies du mot de passe ne sont pas identiques.');
            }
            $passwords->set($me, $password, $clock->now(), $request->getClientIp());
        } catch (ConnectorPasswordRefused $refusal) {
            return $this->page($passwords, $connections, $clock, $me, $refusal->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $return = $request->getSession()->remove(OAuthAuthorizeController::RETURN_SESSION_KEY);
        if (\is_string($return) && str_starts_with($return, $this->generateUrl('app_oauth_authorize', referenceType: UrlGeneratorInterface::ABSOLUTE_URL))) {
            return new RedirectResponse($return, Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('status', $existed
            ? 'Mot de passe du connecteur changé : vos connexions à Claude sont fermées, reconnectez Claude.'
            : 'Mot de passe du connecteur choisi : vous pouvez autoriser Claude.');

        return $this->redirectToRoute('app_connector_connections', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/password/remove', name: 'app_connector_password_remove', methods: ['POST'])]
    public function removePassword(Request $request, ConnectorPasswords $passwords, ConnectorSetting $setting, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($setting, $me);
        $this->checkToken($request, 'connector-password-remove');
        $passwords->remove($me, $clock->now(), $request->getClientIp());
        $this->addFlash('status', 'Mot de passe du connecteur retiré : vos connexions à Claude sont fermées.');

        return $this->redirectToRoute('app_connector_connections', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/connections/{id}/revoke', name: 'app_connector_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revoke(#[MapEntity] OAuthGrant $grant, Request $request, ConnectorSetting $setting, ConnectorConnections $connections, EntityManagerInterface $entityManager, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($setting, $me);
        $this->denyAccessUnlessGranted(ConnectorGrantVoter::REVOKE, $grant);
        $this->checkToken($request, 'connector-revoke-'.$grant->getId());
        $connections->revoke($grant, $me, $clock->now());
        $entityManager->flush();
        $this->addFlash('status', \sprintf('Connexion à %s révoquée.', $grant->getClient()->getClientName()));

        return $this->redirectToRoute('app_connector_connections', status: Response::HTTP_SEE_OTHER);
    }

    private function guard(ConnectorSetting $setting, User $me): void
    {
        if (!$me->isTeacher() || $this->isGranted('IS_IMPERSONATOR') || !$setting->opensTo($me)) {
            throw $this->createNotFoundException('The Claude connector is not open to this account.');
        }
    }

    private function page(ConnectorPasswords $passwords, ConnectorConnections $connections, ClockInterface $clock, User $me, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        return $this->render('connector/connections.html.twig', [
            'password' => $passwords->find($me),
            'connections' => $connections->live($clock->now(), $me),
            'address' => $this->generateUrl('app_mcp', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'error' => $error,
        ], new Response(status: $status));
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Invalid CSRF token.');
        }
    }
}
