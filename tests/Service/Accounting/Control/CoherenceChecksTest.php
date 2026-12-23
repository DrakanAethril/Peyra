<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting\Control;

use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Control\Anomaly;
use App\Service\Accounting\Control\CoherenceChecks;
use App\Service\Accounting\Control\ControlResult;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/** The coherence controls of a dossier (step 5.7), each on a case written by hand. */
final class CoherenceChecksTest extends TestCase
{
    public function testTheNormalSideOfAnAccount(): void
    {
        self::assertSame('D', CoherenceChecks::normalSide('531000'));
        self::assertSame('C', CoherenceChecks::normalSide('281540'));
        self::assertSame('D', CoherenceChecks::normalSide('215400'));
        self::assertSame('C', CoherenceChecks::normalSide('401000'));
        self::assertSame('D', CoherenceChecks::normalSide('409100'));
        self::assertSame('C', CoherenceChecks::normalSide('609100'));
        self::assertSame('D', CoherenceChecks::normalSide('709000'));
        self::assertNull(CoherenceChecks::normalSide('603100'));
        self::assertNull(CoherenceChecks::normalSide('120000'));
        self::assertNull(CoherenceChecks::normalSide('467000'));
    }

    public function testAccountsAbnormallyBalanced(): void
    {
        $result = CoherenceChecks::balances([
            ['number' => '531000', 'label' => 'Caisse', 'balance' => Money::cents(-12_000)],
            ['number' => '512000', 'label' => 'Crédit Coopératif', 'balance' => Money::cents(-250_000)],
            ['number' => '607000', 'label' => 'Achats de marchandises', 'balance' => Money::cents(80_000)],
            ['number' => '609700', 'label' => 'RRR obtenus', 'balance' => Money::cents(-5_000)],
            ['number' => '706000', 'label' => 'Prestations', 'balance' => Money::cents(3_000)],
            ['number' => '603100', 'label' => 'Variation des stocks', 'balance' => Money::cents(-40_000)],
        ]);

        self::assertSame([
            'Caisse 531000',
            'Banque 512000',
            'Produit 706000',
        ], ['Caisse '.$result->anomalies[0]->reference, 'Banque '.$result->anomalies[1]->reference, 'Produit '.$result->anomalies[2]->reference]);
        self::assertCount(3, $result->anomalies);
        self::assertSame('531000 Caisse : solde créditeur 120,00, son sens normal est débiteur.', $result->anomalies[0]->text);
        self::assertStringContainsString('découvert', $result->anomalies[1]->text);
        self::assertSame(Anomaly::ACCOUNT, $result->anomalies[2]->subject);
    }

    public function testThirdPartiesAbnormallyBalanced(): void
    {
        $result = CoherenceChecks::thirdPartyBalances([
            ['code' => 'C0003', 'name' => 'Girard', 'kind' => ThirdPartyKind::Customer, 'balance' => Money::cents(-48_000)],
            ['code' => 'C0004', 'name' => 'Morel', 'kind' => ThirdPartyKind::Customer, 'balance' => Money::cents(12_000)],
            ['code' => 'F0002', 'name' => 'Scierie', 'kind' => ThirdPartyKind::Supplier, 'balance' => Money::cents(1_500)],
            ['code' => 'F0003', 'name' => 'Quincaillerie', 'kind' => ThirdPartyKind::Supplier, 'balance' => Money::cents(-9_900)],
        ]);

        self::assertSame(['C0003', 'F0002'], array_map(static fn (Anomaly $one): ?string => $one->reference, $result->anomalies));
        self::assertSame('Client C0003 Girard : créditeur de 480,00 (l’entreprise lui doit de l’argent).', $result->anomalies[0]->text);
    }

    public function testGapsInTheNumbering(): void
    {
        $numbers = [];
        foreach ([1, 2, 3, 5, 6, 8] as $number) {
            $numbers[] = ['journal' => 'ACH', 'exercise' => '2026', 'number' => $number];
        }
        $numbers[] = ['journal' => 'VTE', 'exercise' => '2026', 'number' => 1];

        $result = CoherenceChecks::numbering($numbers);
        self::assertSame(['ACH-2026 : numéros 4 et 7 absents.'], self::texts($result));
        self::assertTrue(CoherenceChecks::numbering([['journal' => 'BQ', 'exercise' => '2026', 'number' => 1]])->isPassed());
    }

    public function testSequencesOfPieces(): void
    {
        $entry = static fn (int $id, string $journal, bool $sales, string $document, ?string $thirdParty = null, bool $reversal = false, bool $reversed = false): array => ['id' => $id, 'journal' => $journal, 'sales' => $sales, 'document' => $document, 'thirdParty' => $thirdParty, 'reversal' => $reversal, 'reversed' => $reversed];
        $result = CoherenceChecks::documents([
            $entry(1, 'VTE', true, 'FV-2026-0001'),
            $entry(2, 'VTE', true, 'FV-2026-0002'),
            $entry(3, 'VTE', true, 'FV-2026-0005'),
            $entry(4, 'VTE', true, 'FV-2026-0005'),
            // a reversed invoice, its reversal and the invoice entered again are one pièce
            $entry(5, 'VTE', true, 'FV-2026-0006', reversed: true),
            $entry(6, 'VTE', true, 'FV-2026-0006', reversal: true),
            $entry(7, 'VTE', true, 'FV-2026-0006'),
            // two suppliers may number alike; the same supplier twice may not
            $entry(8, 'ACH', false, 'F123', 'F0001'),
            $entry(9, 'ACH', false, 'F123', 'F0002'),
            $entry(10, 'ACH', false, 'f123', 'F0001'),
        ]);

        self::assertSame([
            'VTE · pièce FV-2026-0005 enregistrée deux fois.',
            'ACH · pièce f123 enregistrée deux fois pour le tiers F0001.',
            'VTE · FV-2026-… : numéros 3 et 4 absents dans la suite des factures émises.',
        ], self::texts($result));
        self::assertSame(['4', '10', null], array_map(static fn (Anomaly $one): ?string => $one->reference, $result->anomalies));
    }

    public function testVatAgainstItsBase(): void
    {
        $rates = [BigDecimal::of('20'), BigDecimal::of('10'), BigDecimal::of('5.5'), BigDecimal::of('2.1')];
        $result = CoherenceChecks::vat([
            // 1 250,00 × 20 % = 250,00: right
            ['id' => 1, 'label' => 'ACH · F1', 'lines' => [['601000', Money::cents(125_000)], ['445660', Money::cents(25_000)], ['401000', Money::cents(-150_000)]]],
            // 2 000,00 at 20 % is 400,00, not 412,00: 20,6 %
            ['id' => 2, 'label' => 'VTE · FV-2026-0012', 'lines' => [['411000', Money::cents(241_200)], ['701000', Money::cents(-200_000)], ['445710', Money::cents(-41_200)]]],
            // 1 000 at 20 % and 1 000 at 5,5 %: 255,00, between 42,00 and 400,00 for two VAT lines
            ['id' => 3, 'label' => 'VTE · FV-2026-0013', 'lines' => [['701000', Money::cents(-100_000)], ['701100', Money::cents(-100_000)], ['445710', Money::cents(-20_000)], ['445711', Money::cents(-5_500)], ['411000', Money::cents(225_500)]]],
            // no VAT: an exempt invoice, not checked
            ['id' => 4, 'label' => 'VTE · FV-2026-0014', 'lines' => [['411000', Money::cents(50_000)], ['706000', Money::cents(-50_000)]]],
            // VAT and no base
            ['id' => 5, 'label' => 'ACH · F9', 'lines' => [['445660', Money::cents(1_000)], ['401000', Money::cents(-1_000)]]],
            // 33,33 at 5,5 % is 1,83 (rounded half up)
            ['id' => 6, 'label' => 'ACH · F10', 'lines' => [['601000', Money::cents(3_333)], ['445660', Money::cents(183)], ['401000', Money::cents(-3_516)]]],
        ], $rates);

        self::assertSame(['2', '5'], array_map(static fn (Anomaly $one): ?string => $one->reference, $result->anomalies));
        self::assertSame('VTE · FV-2026-0012 : TVA de 412,00 pour une base hors taxes de 2 000,00, soit 20,6 % ; aucun taux en vigueur (20 %, 10 %, 5,5 %, 2,1 %) ne la donne.', str_replace(["\u{202F}", "\u{A0}"], ' ', $result->anomalies[0]->text));
    }

    /** An advance is a base like another (step 12.2), whether it was booked without its VAT or with it. */
    public function testAnAdvanceIsABase(): void
    {
        $rates = [BigDecimal::of('20'), BigDecimal::of('5.5')];
        $result = CoherenceChecks::vat([
            // A deposit invoice: 1 000,00 at 20 %.
            ['id' => 1, 'label' => 'VTE · FA-1', 'lines' => [['411000', Money::cents(120_000)], ['419100', Money::cents(-100_000)], ['445710', Money::cents(-20_000)]]],
            // The final invoice: 5 000,00, less the 1 000,00 already taxed: 800,00 of VAT.
            ['id' => 2, 'label' => 'VTE · FV-2', 'lines' => [['411000', Money::cents(480_000)], ['419100', Money::cents(100_000)], ['706000', Money::cents(-500_000)], ['445710', Money::cents(-80_000)]]],
            // An advance booked with its VAT (2 862,00) taken back: the invoice bears the VAT of its whole base.
            ['id' => 3, 'label' => 'VTE · FV-3', 'lines' => [['411000', Money::cents(667_800)], ['419100', Money::cents(286_200)], ['701000', Money::cents(-795_000)], ['445710', Money::cents(-159_000)]]],
            // A supplier's deposit invoice.
            ['id' => 4, 'label' => 'ACH · F4', 'lines' => [['409100', Money::cents(50_000)], ['445660', Money::cents(10_000)], ['401000', Money::cents(-60_000)]]],
            // A deposit of 1 000,00 with 250,00 of VAT: no rate gives it.
            ['id' => 5, 'label' => 'VTE · FA-5', 'lines' => [['411000', Money::cents(125_000)], ['419100', Money::cents(-100_000)], ['445710', Money::cents(-25_000)]]],
        ], $rates);

        self::assertSame(['VTE · FA-5 : TVA de 250,00 pour une base hors taxes de 1 000,00, soit 25 % ; aucun taux en vigueur (20 %, 5,5 %) ne la donne.'], self::texts($result));
    }

    public function testDuplicatedThirdParties(): void
    {
        $result = CoherenceChecks::duplicates([
            ['code' => 'C0003', 'name' => 'Girard SARL', 'kind' => ThirdPartyKind::Customer, 'siren' => '512904337'],
            ['code' => 'C0017', 'name' => 'GIRARD', 'kind' => ThirdPartyKind::Customer, 'siren' => '512 904 337'],
            // the same company as a supplier is another account, rightly
            ['code' => 'F0040', 'name' => 'Girard', 'kind' => ThirdPartyKind::Supplier, 'siren' => null],
            ['code' => 'C0020', 'name' => 'Menuiserie Évrard', 'kind' => ThirdPartyKind::Customer, 'siren' => null],
            ['code' => 'C0021', 'name' => 'Menuiserie Evrard', 'kind' => ThirdPartyKind::Customer, 'siren' => null],
        ]);

        self::assertSame([
            'C0003 Girard SARL et C0017 GIRARD : même nom.',
            'C0020 Menuiserie Évrard et C0021 Menuiserie Evrard : même nom.',
        ], self::texts($result));
    }

    /** @return list<string> */
    private static function texts(ControlResult $result): array
    {
        return array_map(static fn (Anomaly $one): string => str_replace(["\u{202F}", "\u{A0}"], ' ', $one->text), $result->anomalies);
    }
}
