<?php

declare(strict_types=1);

namespace App\Controller\Identity;

use App\Entity\Identity\User;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Identity\UserRepository;
use App\Security\Voter\ImpersonationVoter;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * « Se connecter en tant que », from the user menu and from a student's record: picks the account
 * and hands its stable id to the firewall as `_switch_user`. The door is the firewall's, which asks
 * ImpersonationVoter again whatever this screen offered: the parameter works on any address.
 *
 * Every account offered here passed the voter. An administrator is offered teachers (not
 * administrators) and students, the fictitious ones of a test class included; a teacher the
 * students of their classes this year.
 */
#[Route('/teacher/impersonate')]
final class ImpersonationController extends AbstractController
{
    private const int LIMIT = 12;

    #[Route('', name: 'app_impersonate', methods: ['GET'])]
    public function index(#[CurrentUser] User $me): Response
    {
        if ($this->isGranted('IS_IMPERSONATOR')) {
            // One hop: leave the account in use first.
            throw new NotFoundHttpException('Already in another account.');
        }

        return $this->render('identity/impersonate.html.twig', ['administrator' => $me->isAdministrator()]);
    }

    #[Route('/search', name: 'app_impersonate_search', methods: ['GET'])]
    public function search(Request $request, UserRepository $users, SchoolYearRepository $years, #[CurrentUser] User $me): JsonResponse
    {
        $text = QueryValue::trimmed($request, 'q');
        if (mb_strlen($text) < 2) {
            return $this->json([]);
        }
        $found = $me->isAdministrator()
            ? [...$users->searchTeachersNotAdministrators($text, self::LIMIT), ...$users->searchStudentsToEnter($text, null, null, self::LIMIT)]
            : $users->searchStudentsToEnter($text, $me, $years->findCurrent(), self::LIMIT);
        $found = array_values(array_filter($found, fn (User $u): bool => $this->isGranted(ImpersonationVoter::SWITCH, $u)));

        return $this->json(array_map(static fn (User $u): array => [
            'id' => $u->getId(),
            'name' => $u->getSortName(),
            'login' => $u->getLogin().' · '.($u->isTestAccount() ? 'étudiant fictif' : mb_strtolower($u->getKind()->label())),
        ], $found));
    }

    #[Route('', name: 'app_impersonate_start', methods: ['POST'])]
    public function start(Request $request, UserRepository $users): Response
    {
        if (!$this->isCsrfTokenValid('impersonate', $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Invalid CSRF token.');
        }
        $id = PostValue::nullableInt($request, 'user');
        $target = null === $id ? null : $users->find($id);
        if (null === $target) {
            $this->addFlash('status', 'Choisissez une personne dans la liste.');

            return $this->redirectToRoute('app_impersonate', status: Response::HTTP_SEE_OTHER);
        }
        if (!$this->isGranted(ImpersonationVoter::SWITCH, $target)) {
            throw new NotFoundHttpException('Not an account one may enter.');
        }

        return $this->redirectToRoute('app_home', ['_switch_user' => $target->getUserIdentifier()], Response::HTTP_SEE_OTHER);
    }
}
