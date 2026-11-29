<?php

declare(strict_types=1);

namespace App\Tests\Service\Closing\Inventory;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Service\Closing\Inventory\Assistant\AccrualsAssistant;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryExercise;
use App\Service\Closing\Inventory\InventoryRows;
use App\Service\Closing\Inventory\LoanDates;
use PHPUnit\Framework\TestCase;

/** The inventory's small pure rules (step 3.5): the exercise worked on, a loan's due dates, the form's reading. */
final class InventoryRulesTest extends TestCase
{
    public function testTheExerciseIsTheOldestOpenOneOverElseTheDossiersDates(): void
    {
        $dossier = $this->createStub(Dossier::class);
        $closed = new Exercise($dossier, '2025', new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $closed->close();
        $previous = new Exercise($dossier, '2025', new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $current = new Exercise($dossier, '2026', new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));

        self::assertSame($current, InventoryExercise::of([$closed, $current], new \DateTimeImmutable('2026-03-31')));
        self::assertSame($previous, InventoryExercise::of([$current, $previous], new \DateTimeImmutable('2026-02-15')));
        self::assertSame($current, InventoryExercise::of([$closed, $current], new \DateTimeImmutable('2027-01-20')));
        self::assertNull(InventoryExercise::of([$closed], new \DateTimeImmutable('2026-03-31')));
    }

    public function testALoanFallsDueOnTheSameDayOrTheMonthsLast(): void
    {
        self::assertSame('2023-07-31', LoanDates::after(new \DateTimeImmutable('2023-06-30'), 1)->format('Y-m-d'));
        self::assertSame('2028-06-30', LoanDates::after(new \DateTimeImmutable('2023-06-30'), 60)->format('Y-m-d'));
        self::assertSame('2027-01-10', LoanDates::after(new \DateTimeImmutable('2026-03-10'), 10)->format('Y-m-d'));
        self::assertSame('2024-02-29', LoanDates::after(new \DateTimeImmutable('2024-01-30'), 1)->format('Y-m-d'));
        self::assertSame('2027-12-31', LoanDates::after(new \DateTimeImmutable('2026-12-31'), 12)->format('Y-m-d'));
    }

    public function testTheFormIsReadLineByLine(): void
    {
        $context = new InventoryContext(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), static fn (string $number): string => $number);
        $fields = (new AccrualsAssistant())->fields($context);
        $read = InventoryRows::read($fields, [
            ['nature' => 'fnp', 'label' => 'Électricité', 'account' => '606100', 'amount' => '164000', 'vat' => '32800', 'from' => '', 'to' => '', 'counterpart' => '', 'thirdParty' => ''],
            ['nature' => 'cca', 'label' => '', 'account' => '', 'amount' => '', 'vat' => '', 'from' => '', 'to' => '', 'counterpart' => '', 'thirdParty' => ''],
            ['nature' => 'zzz', 'label' => 'Loyer', 'account' => '61', 'amount' => '', 'from' => '2026-13-01'],
        ]);

        self::assertCount(2, $read['lines']);
        self::assertSame(['nature' => 'fnp', 'label' => 'Électricité', 'account' => '606100', 'amount' => 164_000, 'vat' => 32_800, 'from' => '', 'to' => '', 'counterpart' => '', 'thirdParty' => ''], $read['lines'][0]);
        self::assertSame('cca', $read['lines'][1]['nature']);
        self::assertSame(['account', 'from', 'amount'], array_keys($read['errors'][1]));

        $loans = InventoryRows::read([new \App\Service\Closing\Inventory\InventoryField('rate', 'Cours', \App\Service\Closing\Inventory\InventoryFieldType::Decimal)], [['rate' => '1,0850'], ['rate' => '0,8']]);
        self::assertSame([['rate' => '1.085'], ['rate' => '0.8']], $loans['lines']);
    }
}
