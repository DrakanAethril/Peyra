<?php

declare(strict_types=1);

namespace App\Tests\Service\Connector;

use App\Service\Connector\StrongPassword;
use PHPUnit\Framework\TestCase;

/** The connector password's strength rule, recopied from Formatool's StrongPassword. */
final class StrongPasswordTest extends TestCase
{
    public function testAStrongPasswordPasses(): void
    {
        self::assertNull(StrongPassword::refusal('Connecteur-2026!', 'prof.durand'));
    }

    public function testRefusesAWeakPasswordWithItsReason(): void
    {
        self::assertStringContainsString('12 caractères', (string) StrongPassword::refusal('Court-1!', 'prof.durand'));
        self::assertStringContainsString('majuscule', (string) StrongPassword::refusal('tout-en-minuscules-1', 'prof.durand'));
        self::assertStringContainsString('majuscule', (string) StrongPassword::refusal('SansChiffreNiSigne', 'prof.durand'));
        self::assertStringContainsString('identifiant', (string) StrongPassword::refusal('Prof.Durand-2026!', 'prof.durand'));
    }
}
