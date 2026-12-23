<?php

declare(strict_types=1);

namespace App\Tests\Service\Closing\Inventory;

use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\EntryState;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Closing\InventoryWorkState;
use App\Service\Closing\Inventory\InventoryBoardRow;
use App\Service\Closing\Inventory\InventoryLoans;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The demonstration's inventory of 2026 through its door (step 3.5): proposed only once the dossier's
 * date reaches 31/12/2026, then each cycle's entry on the dossier's own accounts - the amounts worked
 * out by hand from the prepared data (`donnees/demo/operations-2026.md` § 3.4, the opening balance of
 * `fixtures/demo/entries.yaml`) -, passed through the gateway, and the loans' capital due within a year
 * read by the annexe.
 */
final class InventoryWorksTest extends KernelTestCase
{
    private Dossier $dossier;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', new \DateTimeImmutable('2026-11-28 09:00'));
        $this->dossier = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
    }

    public function testTheInventoryOf2026(): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            $works = self::getContainer()->get(InventoryWorks::class);
            $exercise = $works->exercise($this->dossier) ?? throw new \LogicException('2026');
            self::assertSame('2026', $exercise->getCode(), '2025 est clos : l’inventaire est celui de 2026.');
            self::assertNull($works->proposal($this->dossier, $exercise, InventoryWorkKind::Accruals, $works->computation($this->dossier, $exercise, InventoryWorkKind::Accruals)), 'Au 31/03, rien ne se propose.');

            $this->dossier->moveDate(new \DateTimeImmutable('2026-12-31'), new \DateTimeImmutable('2026-11-28 09:05'));
            $lines = fn (InventoryWorkKind $kind): array => array_map(
                static fn ($line): array => [$line->account, $line->thirdParty, $line->debit, $line->credit],
                ($works->proposal($this->dossier, $exercise, $kind, $works->computation($this->dossier, $exercise, $kind)) ?? throw new \LogicException($kind->value))->lines,
            );

            // Assurances 14 280,00 × 9/12; Les Tilleuls 12 960,00 + 2 592,00; électricité 1 640,00 + 328,00;
            // laquage 520,00 + 104,00; Hartmann 124,80; congés payés 23 283,78 and their charges at 43 % 10 012,03
            // (step 12.3, employee by employee in tests/Service/Payroll/Engine/reference/revue_12_3.py).
            self::assertSame([
                ['486000', '', 1_071_000, 0], ['616100', '', 0, 1_071_000],
                ['418100', '', 1_555_200, 0], ['704000', '', 0, 1_296_000], ['445870', '', 0, 259_200],
                ['606100', '', 164_000, 0], ['445860', '', 32_800, 0], ['408100', '', 0, 196_800],
                ['604000', '', 52_000, 0], ['445860', '', 10_400, 0], ['408100', '', 0, 62_400],
                ['409800', '401HART', 12_480, 0], ['609000', '', 0, 12_480],
                ['641200', '', 2_328_378, 0], ['428200', '', 0, 2_328_378],
                ['645100', '', 1_001_203, 0], ['438200', '', 0, 1_001_203],
            ], $lines(InventoryWorkKind::Accruals));

            // Opening stocks 41 352,18, 4 953,10, 11 940,00, 7 847,80 cancelled; counted 44 870,00, 5 210,00,
            // 14 200,00, 9 300,00; the raw materials' 1 150,00 written back and charged again.
            self::assertSame([
                ['603100', '', 4_135_218, 0], ['310000', '', 0, 4_135_218], ['310000', '', 4_487_000, 0], ['603100', '', 0, 4_487_000],
                ['603200', '', 495_310, 0], ['321000', '', 0, 495_310], ['321000', '', 521_000, 0], ['603200', '', 0, 521_000],
                ['713300', '', 1_194_000, 0], ['331000', '', 0, 1_194_000], ['331000', '', 1_420_000, 0], ['713300', '', 0, 1_420_000],
                ['713500', '', 784_780, 0], ['355000', '', 0, 784_780], ['355000', '', 930_000, 0], ['713500', '', 0, 930_000],
                ['391000', '', 115_000, 0], ['781730', '', 0, 115_000], ['681730', '', 115_000, 0], ['391000', '', 0, 115_000],
            ], $lines(InventoryWorkKind::Stocks));

            // Rivoire: 18 432,60 to 416, half of 15 360,50 depreciated.
            self::assertSame([
                ['416000', '411RIVO', 1_843_260, 0], ['411RIVO', '', 0, 1_843_260], ['681740', '', 768_025, 0], ['491000', '', 0, 768_025],
            ], $lines(InventoryWorkKind::Receivables));

            // E0002's interest of 10/01/2027, 189,94 × 20 / 30.
            self::assertSame([['661160', '', 12_663, 0], ['168800', '', 0, 12_663]], $lines(InventoryWorkKind::Loans));

            foreach ([InventoryWorkKind::Accruals, InventoryWorkKind::Stocks, InventoryWorkKind::Receivables, InventoryWorkKind::Loans] as $kind) {
                $check = $works->post($this->dossier, $exercise, $kind, 'test');
                self::assertTrue($check->posted, $kind->value.' : '.implode(' ', $check->errors));
                self::getContainer()->get(EntityManagerInterface::class)->flush();
            }
            $entries = $works->standing($this->dossier, 'INV-REG-2026');
            self::assertCount(1, $entries);
            self::assertSame([EntryState::Draft, '2026-12-31', 'OD'], [$entries[0]->getState(), $entries[0]->getEntryDate()->format('Y-m-d'), $entries[0]->getJournal()->getCode()]);

            $board = $works->board($this->dossier, $exercise, true);
            $states = array_combine(array_map(static fn (InventoryBoardRow $row): string => $row->document, $board), array_map(static fn (InventoryBoardRow $row): InventoryWorkState => $row->state, $board));
            self::assertSame(InventoryWorkState::Posted, $states['INV-REG-2026']);
            self::assertSame(InventoryWorkState::Posted, $states['INV-EMP-2026']);
            self::assertSame(InventoryWorkState::Empty, $states['INV-TIT-2026']);
            self::assertSame(InventoryWorkState::Nothing, $states['EXT-2026'], 'Rien à extourner de 2025.');
            self::assertSame(InventoryWorkState::ToPost, $states['DOT-2026-12-31']);

            // The annexe: 8 492,38 of E0001 and 9 199,26 of E0002 fall due in 2027.
            self::assertSame(['164100' => 849_238, '164200' => 919_926], array_map(static fn ($money): int => $money->cents, self::getContainer()->get(InventoryLoans::class)->dueWithinYear($this->dossier, $exercise, new \DateTimeImmutable('2026-12-31'))));
        });
    }
}
