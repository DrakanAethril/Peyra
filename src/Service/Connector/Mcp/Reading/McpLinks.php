<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Identity\SchoolClass;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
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

    /** The class's page in Classes (step 10.15). */
    public function schoolClass(SchoolClass $class): string
    {
        return $this->urls->generate('app_teacher_class', ['id' => $class->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** The live follow-up of a mission given (step 10.15): where the teacher sees each copy and corrects. */
    public function follow(MissionAssignment $assignment): string
    {
        return $this->urls->generate('app_mission_follow', ['id' => $assignment->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** A distribution's page (step 10.16a): its copies, made in the background, and « Avancer la date des dossiers ». */
    public function distribution(Distribution $distribution): string
    {
        return $this->urls->generate('app_library_distribution', ['id' => $distribution->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** A mission's page in Bibliothèque › Missions (step 10.16a). */
    public function mission(Mission $mission): string
    {
        return $this->urls->generate('app_mission', ['id' => $mission->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** Mission › Corrigé, where the teacher reviews a key Peyra played from Claude's gestures. */
    public function reviewTab(Mission $mission): string
    {
        return $this->urls->generate('app_mission_answer_key', ['id' => $mission->getId()], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
