<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier;

use App\Service\Dossier\IntraCommunityVatNumber;
use PHPUnit\Framework\TestCase;

/** The key of the French VAT number, (12 + 3 × (SIREN mod 97)) mod 97: the demonstration's number is found again. */
final class IntraCommunityVatNumberTest extends TestCase
{
    public function testTheKeyOfASiren(): void
    {
        self::assertSame('FR36999412736', IntraCommunityVatNumber::fromSiren('999412736'), 'Le numéro de fixtures/demo/company.yaml.');
        self::assertSame('FR54999300125', IntraCommunityVatNumber::fromSiren('999300125'));
        self::assertSame('FR12000000000', IntraCommunityVatNumber::fromSiren('000000000'), 'Une clé à deux chiffres, zéro compris.');
    }

    public function testASirenHasNineDigits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IntraCommunityVatNumber::fromSiren('99941273');
    }
}
