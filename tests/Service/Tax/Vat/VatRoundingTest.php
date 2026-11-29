<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Tax\Vat\VatRounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VatRoundingTest extends TestCase
{
    /** @return iterable<string, array{int, int}> */
    public static function cases(): iterable
    {
        yield '9 720,49 → 9 720' => [972049, 9720];
        yield '9 720,50 → 9 721' => [972050, 9721];
        yield '0,49 → 0' => [49, 0];
        yield '−0,50 → −1' => [-50, -1];
        yield '−12,49 → −12' => [-1249, -12];
        yield '0 → 0' => [0, 0];
    }

    #[DataProvider('cases')]
    public function testRoundsToTheNearestEuroHalfAwayFromZero(int $cents, int $euros): void
    {
        self::assertSame($euros, VatRounding::euros($cents));
    }
}
