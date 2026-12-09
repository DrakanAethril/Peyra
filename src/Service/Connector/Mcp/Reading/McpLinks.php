<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** The addresses the connector gives the teacher, absolute: the model hands them over as they are. */
final readonly class McpLinks
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    /** The template's page in Bibliothèque › Dossiers modèles (a published model's). */
    public function template(Dossier $template): string
    {
        return $this->urls->generate('app_library_template', ['dossier' => $template->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** The construction's own page (step 10.14): where the teacher follows what Claude sends and publishes. */
    public function build(DossierBuild $build): string
    {
        return $this->urls->generate('app_library_build', ['id' => $build->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
