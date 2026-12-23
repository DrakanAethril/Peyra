<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Help\HelpTopics;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;

/** The « ? » of the teacher space's top bar (step 7.8) and of a dossier's, for a teacher (step 11.1): the article of the screen, else the contents. */
final readonly class HelpExtension
{
    public function __construct(private RequestStack $requests, private UrlGeneratorInterface $urls)
    {
    }

    #[AsTwigFunction('help_path')]
    public function path(): string
    {
        $route = $this->requests->getCurrentRequest()?->attributes->get('_route');
        $slug = HelpTopics::slugFor(\is_string($route) ? $route : null);

        return null === $slug ? $this->urls->generate('app_help') : $this->urls->generate('app_help_article', ['slug' => $slug]);
    }
}
