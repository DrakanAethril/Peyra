<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Service\Mission\Correction\LiasseCorrections;
use App\Service\Tax\Liasse\LiasseForms;
use App\Tests\Service\Tax\Vat\VatFixture;
use PHPUnit\Framework\TestCase;

/** The tax return corrected by comparison (step 3.7b): the cases that differ from the answer key's, in the forms' order, the 2065 included. */
final class LiasseCorrectionsTest extends TestCase
{
    use VatFixture;

    public function testOnlyTheCasesThatDifferAreListed(): void
    {
        $forms = LiasseForms::of(self::regulatoryOn('2026-12-31'));
        $cases = array_sum(array_map(static fn ($line): int => \count($line->presentCodes()), $forms->lines())) + 3;

        $same = LiasseCorrections::rows($forms, ['FD' => 100, 'HN' => 50], ['FD' => 100, 'HN' => 50, 'FE' => 0]);
        self::assertSame([], $same['rows']);
        self::assertSame($cases, $same['compared']);

        // The student put the sales in services and forgot the deficit of the 2065.
        $wrong = LiasseCorrections::rows($forms, ['FG' => 100, '2065-loss' => 0], ['FD' => 100, '2065-loss' => 400]);
        self::assertSame([
            ['code' => 'FD', 'form' => '2052', 'label' => 'Production vendue - biens', 'filed' => 0, 'expected' => 100],
            ['code' => 'FG', 'form' => '2052', 'label' => 'Production vendue - services', 'filed' => 100, 'expected' => 0],
            ['code' => '', 'form' => '2065', 'label' => 'Déficit', 'filed' => 0, 'expected' => 400],
        ], $wrong['rows']);
    }
}
