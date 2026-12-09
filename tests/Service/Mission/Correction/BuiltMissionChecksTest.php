<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Enum\Mission\SpotOutcome;
use App\Service\Mission\Correction\BuiltMissionChecks;
use App\Service\Mission\Correction\PieceComparison;
use App\Service\Mission\Correction\PieceFinding;
use PHPUnit\Framework\TestCase;

/**
 * The check of a construction names the pièces whose trap its answer key leaves unspotted (recette 10.17: « une pièce
 * piégée non repérée » named none).
 */
final class BuiltMissionChecksTest extends TestCase
{
    public function testTheUnspottedTrapsAreNamed(): void
    {
        $pieces = new PieceComparison([
            new PieceFinding(1, 'CD-2604-0007', PieceFinding::SLIP, 'line.0.account', 'account', SpotOutcome::Corrected),
            new PieceFinding(2, 'PAM-26-0318', PieceFinding::SLIP, 'vat.0.rate', 'rate', SpotOutcome::Missed),
            new PieceFinding(3, 'CD-2604-0007', PieceFinding::DUPLICATE, null, null, SpotOutcome::Missed),
        ], []);

        self::assertSame('une pièce piégée non repérée : PAM-26-0318 (erreur glissée vat.0.rate), CD-2604-0007 (doublon non écarté)', BuiltMissionChecks::missed($pieces));
        self::assertSame('une pièce piégée non repérée', BuiltMissionChecks::missed(new PieceComparison([], [])));
    }
}
