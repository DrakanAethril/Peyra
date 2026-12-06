<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Platform;

use App\Service\EInvoicing\Platform\PlatformDirectory;
use PHPUnit\Framework\TestCase;

/** The simulated directory (step 6.3d): a professional established in France, with a SIREN of nine digits. */
final class PlatformDirectoryTest extends TestCase
{
    public function testAFrenchProfessionalWithASirenIsConnected(): void
    {
        self::assertTrue(PlatformDirectory::connects(false, 'FR', '512904331'));
        self::assertTrue(PlatformDirectory::connects(false, null, '512904331'));
        self::assertFalse(PlatformDirectory::connects(true, 'FR', '512904331'));
        self::assertFalse(PlatformDirectory::connects(false, 'BE', '512904331'));
        self::assertFalse(PlatformDirectory::connects(false, 'FR', '51290433'));
        self::assertFalse(PlatformDirectory::connects(false, 'FR', null));
        self::assertFalse(PlatformDirectory::isWellFormed('5129 04331'));
    }

    public function testTheDirectoryIsTheDossierParties(): void
    {
        $parties = [
            ['siren' => '512904331', 'individual' => false, 'country' => 'FR'],
            ['siren' => '732829320', 'individual' => true, 'country' => 'FR'],
        ];

        self::assertTrue(PlatformDirectory::isConnected($parties, '512904331'));
        self::assertFalse(PlatformDirectory::isConnected($parties, '732829320'), 'An individual is not in the directory.');
        self::assertFalse(PlatformDirectory::isConnected($parties, '409876543'));
        self::assertFalse(PlatformDirectory::isConnected($parties, null));
    }
}
