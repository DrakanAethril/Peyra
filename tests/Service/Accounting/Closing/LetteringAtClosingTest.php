<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting\Closing;

use App\Service\Accounting\Closing\ClosingLine;
use App\Service\Accounting\Closing\LetteringAtClosing;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

final class LetteringAtClosingTest extends TestCase
{
    public function testKeysWhoseOpenLinesSettleEachOtherAreToLetter(): void
    {
        self::assertSame(1, LetteringAtClosing::keysToLetter([
            // C0001: 1 200,00 invoiced, 1 200,00 received, not lettered.
            self::line('411000', 'C0001', 120_000, 0),
            self::line('411000', 'C0001', 0, 120_000),
            // C0002: owes 240,00.
            self::line('411000', 'C0002', 24_000, 0),
            // F0001: settled and lettered.
            self::line('401000', 'F0001', 0, 60_000, 'A'),
            self::line('401000', 'F0001', 60_000, 0, 'A'),
            // F0002: paid in part.
            self::line('401000', 'F0002', 0, 100_000),
            self::line('401000', 'F0002', 40_000, 0),
        ]));
    }

    public function testAGroupSharedWithALaterExerciseIsNamed(): void
    {
        self::assertSame(['A sur 411000 · C0001'], LetteringAtClosing::crossing([
            ['account' => '411000', 'thirdParty' => 'C0001', 'letter' => 'A', 'closing' => true],
            ['account' => '411000', 'thirdParty' => 'C0001', 'letter' => 'a', 'closing' => false],
            ['account' => '401000', 'thirdParty' => 'F0001', 'letter' => 'B', 'closing' => true],
            ['account' => '401000', 'thirdParty' => 'F0001', 'letter' => 'B', 'closing' => true],
            ['account' => '401000', 'thirdParty' => 'F0002', 'letter' => 'C', 'closing' => false],
        ]));
    }

    private static function line(string $account, string $thirdParty, int $debit, int $credit, ?string $letter = null): ClosingLine
    {
        return new ClosingLine($account, true, $thirdParty, $letter, Money::cents($debit), Money::cents($credit), null, 'P', 'L');
    }
}
