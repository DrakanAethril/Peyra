<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Entity\Dossier\Dossier;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** The addresses the connector gives the teacher, absolute: the model hands them over as they are. */
final readonly class McpLinks
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    /** The template's page in Bibliothèque › Dossiers modèles (the construction's own page comes with step 10.14). */
    public function template(Dossier $template): string
    {
        return $this->urls->generate('app_library_template', ['dossier' => $template->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
