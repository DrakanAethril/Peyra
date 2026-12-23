<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Dossier\Dossier;
use App\Service\Dossier\TakeAway\TakeAwayAccess;
use Twig\Attribute\AsTwigFunction;

/** `take_away_offered(dossier)`: whether the Système d'information draws « Emporter le dossier » (step 6.4a). */
final class TakeAwayExtension
{
    #[AsTwigFunction('take_away_offered')]
    public function offered(Dossier $dossier): bool
    {
        return TakeAwayAccess::isOffered($dossier);
    }
}
