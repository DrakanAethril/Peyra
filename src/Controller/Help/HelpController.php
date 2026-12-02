<?php

declare(strict_types=1);

namespace App\Controller\Help;

use App\Entity\Identity\User;
use App\Service\Help\HelpLibrary;
use App\Service\Help\HelpSearch;
use App\Service\Shared\QueryValue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Aide (lot 7, step 7.1): the contents page in three sections, opened by the teacher space's « ? »,
 * and an article with its outline on the right and the next article. Teachers and administrators
 * only - under /teacher, a student gets the 404 of access_control. Step 7.8 adds the search of Ctrl K
 * (the Turbo Frame the palette loads) and the « Premiers pas » path's hide / show gesture; the help
 * of each screen is HelpTopics', read by the « ? ».
 */
final class HelpController extends AbstractController
{
    #[Route('/teacher/help', name: 'app_help', methods: ['GET'])]
    public function index(HelpLibrary $help, #[CurrentUser] User $me): Response
    {
        return $this->render('help/index.html.twig', [
            'stepsHidden' => $me->isFirstStepsHidden(),
            'sections' => HelpLibrary::bySection($help->all()),
        ]);
    }

    /** The help's lines in Ctrl K, answered as the Turbo Frame `px-cmdk-results`. */
    #[Route('/teacher/help-search', name: 'app_help_search', methods: ['GET'])]
    public function search(Request $request, HelpSearch $search): Response
    {
        $query = mb_substr(QueryValue::trimmed($request, 'q'), 0, 100);

        return $this->render('dossier/_search_results.html.twig', [
            'query' => $query,
            'scope' => 'dans l’aide',
            'sections' => $search->search($query),
        ]);
    }

    #[Route('/teacher/help/{slug}', name: 'app_help_article', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['GET'])]
    public function article(string $slug, HelpLibrary $help): Response
    {
        $articles = $help->all();
        $article = array_values(array_filter($articles, static fn ($a): bool => $a->slug === $slug))[0] ?? null;
        if (null === $article) {
            throw $this->createNotFoundException();
        }

        return $this->render('help/article.html.twig', [
            'article' => $article,
            'next' => HelpLibrary::after($articles, $article),
        ]);
    }

    /** « Masquer le parcours » on the home, « Afficher le parcours Premiers pas » on the contents page. */
    #[Route('/teacher/help/first-steps/{action}', name: 'app_help_first_steps', requirements: ['action' => 'hide|show'], methods: ['POST'], priority: 10)]
    public function firstSteps(string $action, Request $request, EntityManagerInterface $entities, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        if (!$this->isCsrfTokenValid('help-first-steps', $request->request->getString('_token'))) {
            throw new NotFoundHttpException('Invalid CSRF token.');
        }
        $me->hideFirstSteps('hide' === $action ? $clock->now() : null);
        $entities->flush();

        return $this->redirectToRoute('hide' === $action ? 'app_teacher_home' : 'app_help', status: Response::HTTP_SEE_OTHER);
    }
}
