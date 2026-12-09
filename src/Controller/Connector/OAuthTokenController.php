<?php

declare(strict_types=1);

namespace App\Controller\Connector;

use App\Repository\Connector\OAuthClientRepository;
use App\Service\Connector\OAuth\OAuthException;
use App\Service\Connector\OAuth\TokenIssuer;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The token endpoint of the connector: a code, or a refresh token, exchanged for a new pair
 * (recopied from Formatool).
 *
 * Form-encoded as RFC 6749 wants it (claude.ai sends nothing else), public clients only - the
 * client names itself with `client_id`, and PKCE or the rotation of the refresh token is what
 * proves it. Every answer, success or error, carries `Cache-Control: no-store`.
 */
final class OAuthTokenController extends AbstractController
{
    #[Route(path: '/oauth/token', name: 'app_oauth_token', methods: ['POST'])]
    public function token(Request $request, OAuthClientRepository $clients, TokenIssuer $issuer, ClockInterface $clock): JsonResponse
    {
        $now = $clock->now();
        try {
            // A public client usually names itself in the body; some send HTTP Basic with an empty
            // password instead, which says the same thing.
            $clientId = PostValue::trimmed($request, 'client_id', (string) $request->getUser());
            $client = $clients->findOneByClientId($clientId) ?? throw OAuthException::invalidClient('Unknown client_id.');
            $resource = $request->request->getString('resource');

            $pair = match ($request->request->getString('grant_type')) {
                'authorization_code' => $issuer->exchangeCode(
                    $client,
                    $request->request->getString('code'),
                    $request->request->getString('redirect_uri'),
                    $request->request->getString('code_verifier'),
                    '' === $resource ? null : $resource,
                    $now,
                ),
                'refresh_token' => $issuer->refresh($client, $request->request->getString('refresh_token'), $now),
                default => throw new OAuthException('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.'),
            };

            return $this->noStore(new JsonResponse($pair->toArray()));
        } catch (OAuthException $exception) {
            return $this->noStore(new JsonResponse($exception->toArray(), $exception->status));
        }
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
