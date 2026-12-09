<?php

declare(strict_types=1);

namespace App\Controller\Connector;

use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorAccess;
use App\Service\Connector\ConnectorConnections;
use App\Service\Connector\ConnectorSetting;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Paramètres › Administration › Connecteur Claude (conception § 17.7.1): Peyra's stand-in for
 * Formatool's feature switch - three positions (fermé, administrateurs seulement, tous les
 * enseignants), written to the administration journal - and every live connection (teacher, client,
 * last use) with « Révoquer ». Administrators only (`access_control`).
 */
#[Route('/teacher/admin/connector')]
final class ConnectorAdminController extends AbstractController
{
    #[Route('', name: 'app_admin_connector', methods: ['GET'])]
    public function index(ConnectorSetting $setting, ConnectorConnections $connections, ClockInterface $clock): Response
    {
        return $this->page($setting, $connections, $clock);
    }

    #[Route('/access', name: 'app_admin_connector_access', methods: ['POST'])]
    public function access(Request $request, ConnectorSetting $setting, ConnectorConnections $connections, EntityManagerInterface $entityManager, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-connector-access');
        $access = ConnectorAccess::tryFrom($request->request->getString('access'));
        if (null === $access) {
            return $this->page($setting, $connections, $clock, 'Choisissez une des trois positions.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($setting->change($access, $me, $clock->now())) {
            $entityManager->flush();
            $this->addFlash('status', \sprintf('Connecteur Claude : %s.', mb_strtolower($access->label())));
        }

        return $this->redirectToRoute('app_admin_connector', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/connections/{id}/revoke', name: 'app_admin_connector_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revoke(#[MapEntity] OAuthGrant $grant, Request $request, ConnectorConnections $connections, EntityManagerInterface $entityManager, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->checkToken($request, 'admin-connector-revoke-'.$grant->getId());
        $connections->revoke($grant, $me, $clock->now());
        $entityManager->flush();
        $this->addFlash('status', \sprintf('Connexion de %s à %s révoquée.', $grant->getUser()->getDisplayName(), $grant->getClient()->getClientName()));

        return $this->redirectToRoute('app_admin_connector', status: Response::HTTP_SEE_OTHER);
    }

    private function page(ConnectorSetting $setting, ConnectorConnections $connections, ClockInterface $clock, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        return $this->render('admin/connector.html.twig', [
            'access' => $setting->current(),
            'row' => $setting->row(),
            'positions' => ConnectorAccess::cases(),
            'connections' => $connections->live($clock->now()),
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
