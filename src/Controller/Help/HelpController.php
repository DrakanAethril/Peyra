<?php

declare(strict_types=1);

namespace App\Controller\Help;

use App\Service\Help\HelpLibrary;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Aide (lot 7, step 7.1): the contents page in three sections, opened by the teacher space's « ? »,
 * and an article with its outline on the right and the next article. Teachers and administrators
 * only - under /teacher, a student gets the 404 of access_control. No help per screen, no search,
 * no « Premiers pas » path (deferred on 2026-11-28).
 */
final class HelpController extends AbstractController
{
    #[Route('/teacher/help', name: 'app_help', methods: ['GET'])]
    public function index(HelpLibrary $help): Response
    {
        return $this->render('help/index.html.twig', [
            'sections' => HelpLibrary::bySection($help->all()),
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
}
