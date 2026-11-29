<?php

declare(strict_types=1);

namespace App\Controller\Identity;

use App\Service\Shared\Changelog\Changelog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Journal des versions » (plan 7.6): what each delivery changed, from config/changelog.yaml.
 * In the public shell like « À propos », readable without signing in: nothing here is private.
 */
final class ChangelogController extends AbstractController
{
    #[Route('/changelog', name: 'app_changelog', methods: ['GET'])]
    public function index(Changelog $changelog): Response
    {
        return $this->render('identity/changelog.html.twig', ['releases' => $changelog->releases()]);
    }
}
