<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where a construction « Avec Claude » stands (conception § 17.5.1), carried by its template (Dossier::$buildState) until
 * it is published: chunks received and installed, the automatic check running, a check that found faults, a check that
 * passed, published. While it is built or checked, the template is read and never written (DossierRouteListener); to
 * correct or to review, its author works in it like in any template. Until published, it is neither shared, duplicated
 * nor distributed (TemplateVoter).
 */
enum DossierBuildState: string implements HasBadge
{
    case Building = 'building';
    case Checking = 'checking';
    case ToCorrect = 'to_correct';
    case ToReview = 'to_review';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Building => 'En construction',
            self::Checking => 'Contrôle en cours',
            self::ToCorrect => 'À corriger',
            self::ToReview => 'À relire',
            self::Published => 'Publiée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Building, self::Checking => BadgeTone::Info,
            self::ToCorrect => BadgeTone::Danger,
            self::ToReview => BadgeTone::Warning,
            self::Published => BadgeTone::Success,
        };
    }

    /** Whether its template refuses every write: Peyra is the only one writing in it. */
    public function isReadOnly(): bool
    {
        return self::Building === $this || self::Checking === $this;
    }
}
