<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics;

use App\Doctrine\LedgerRefused;
use App\Entity\Accounting\Entry;
use App\Entity\Analytics\AnalyticAllocation;
use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Analytics\AnalyticMovementKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Analytics\AnalyticMovements;
use App\Service\Analytics\AnalyticReader;
use App\Service\Analytics\AnalyticReconciliation;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Shared\Money;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The ventilation carried by the entry lines (step 5.1), written by the Ledger: the account's
 * ventilation by default, a typed one shared out to the cent, a reversal that mirrors it, a
 * validated line's ventilation frozen, and the readings over it - amounts worked out by hand.
 */
final class AnalyticLedgerTest extends KernelTestCase
{
    use BuildsLedger;

    public function testTheDefaultAndATypedVentilationAreSharedOutToTheCent(): void
    {
        $dossier = $this->analyticDossier();
        $entry = $this->purchase($dossier, '');

        // 3 465,10 by default ATELIER:80 ADMINISTRATION:20: 2 772,08 + 693,02.
        self::assertSame([['ATELIER', '80.0000', 277_208], ['ADMINISTRATION', '20.0000', 69_302]], self::shares($entry, 0));
        self::assertSame([], self::shares($entry, 1));

        // 1 000,00 at ATELIER 33,3333 %, the rest of CENTRES to ADMINISTRATION (66,6667 %), and FENETRES:
        // 333,3333 → 333,33 ; 666,6667 → 666,66 + the cent left (larger remainder) = 666,67 ; 1 000,00.
        $other = $this->purchase($dossier, 'atelier:33,3333 ADMINISTRATION FENETRES', '1000.00');
        self::assertSame([['ATELIER', '33.3333', 33_333], ['ADMINISTRATION', '66.6667', 66_667], ['FENETRES', '100.0000', 100_000]], self::shares($other, 0));
    }

    public function testWhatAVentilationRefuses(): void
    {
        $dossier = $this->analyticDossier();
        $ledger = self::getContainer()->get(Ledger::class);
        try {
            $ledger->draft($dossier, new EntryDraft('ACH', new \DateTimeImmutable('2026-01-08'), 'FA-1', 'Achat', [
                new EntryLineDraft('607000', '', '', Money::euros('100.00'), null, null, 'MAGASIN'),
                new EntryLineDraft('401000', 'F0001', '', null, Money::euros('100.00'), null, 'ATELIER'),
            ]), 'test');
            self::fail('Une ventilation illisible est refusée.');
        } catch (EntryRefused $refused) {
            self::assertSame([
                'line.0.analytic' => 'MAGASIN n’est ni une section ni une clé du dossier.',
                'line.1.analytic' => 'Seuls les comptes de charges (classe 6) et de produits (classe 7) se ventilent.',
            ], $refused->errors);
        }
    }

    public function testAReversalMirrorsItsVentilationAndAValidatedOneIsFrozen(): void
    {
        $dossier = $this->analyticDossier();
        $entry = $this->purchase($dossier, 'ATELIER');
        $ledger = self::getContainer()->get(Ledger::class);
        $ledger->validate([$entry], 'test');
        $reversal = $ledger->reverse($entry, new \DateTimeImmutable('2026-01-31'), 'test');

        // The reversal's 607000 line is a credit of 3 465,10, still on ATELIER at 100 %.
        self::assertSame([['ATELIER', '100.0000', 346_510]], self::shares($reversal, 0));
        self::assertSame(346_510, $reversal->getLines()[0]->getCredit()->cents);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->remove($entry->getLines()[0]->getAllocations()[0]);
        $this->expectException(LedgerRefused::class);
        $entityManager->flush();
    }

    public function testTheReadingsAndTheReconciliation(): void
    {
        $dossier = $this->analyticDossier();
        $this->purchase($dossier, '');
        $this->purchase($dossier, 'ATELIER:50', '1000.00');
        self::getContainer()->get(AnalyticMovements::class)->record($dossier, AnalyticMovementKind::Supplementary, '2026-01-31', 'Travail de l’exploitant', '', [['section' => 'ADMINISTRATION', 'amount' => '500']], 'test');
        $axis = self::getContainer()->get(AnalyticAxisRepository::class)->findOneBy(['code' => 'CENTRES']) ?? throw new \LogicException('CENTRES');
        $reader = self::getContainer()->get(AnalyticReader::class);
        [$from, $to] = [new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')];

        // ADMINISTRATION: 693,02 + the 500,00 supplétive ; ATELIER: 2 772,08 + 500,00 (half of the 1 000,00).
        $balance = $reader->balance($axis, $from, $to, EntryScope::WithDrafts);
        self::assertSame(['ADMINISTRATION' => 119_302, 'ATELIER' => 327_208], array_combine(
            array_map(static fn ($section): string => $section->section->getCode(), $balance),
            array_map(static fn ($section): int => $section->total()->charges->cents, $balance),
        ));
        self::assertCount(2, $reader->ledger($balance[1]->section, $from, $to, EntryScope::WithDrafts));

        // A = 4 465,10 ; E = 4 465,10 + 500,00 = 4 965,10 ; F = 3 965,10 + 500,00 = 4 465,10 ; G = 500,00 (the half not ventilated).
        $table = AnalyticReconciliation::compute($reader->reconciliation($dossier, $axis, $from, $to, EntryScope::WithDrafts));
        self::assertSame([446_510, 0, 0, 50_000, 496_510, 446_510, 50_000], array_map(static fn ($row): int => $row->amount->cents, $table['charges']));
        self::assertSame(-446_510, $table['control']->cents);
        self::assertSame(-446_510, $table['result'][1]->amount->cents);
    }

    private function analyticDossier(): Dossier
    {
        $dossier = $this->ledgerDossier();
        $container = self::getContainer();
        $structure = $container->get(AnalyticStructure::class);
        $axes = $container->get(AnalyticAxisRepository::class);
        self::assertSame([], $structure->createAxis($dossier, 'CENTRES', 'Centres', 'test'));
        self::assertSame([], $structure->createAxis($dossier, 'FAMILLES', 'Familles', 'test'));
        $centres = $axes->findOneBy(['code' => 'CENTRES']) ?? throw new \LogicException('CENTRES');
        $familles = $axes->findOneBy(['code' => 'FAMILLES']) ?? throw new \LogicException('FAMILLES');
        self::assertSame([], $structure->createSection($centres, 'ATELIER', 'Atelier', 'test'));
        self::assertSame([], $structure->createSection($centres, 'ADMINISTRATION', 'Administration', 'test'));
        self::assertSame([], $structure->createSection($familles, 'FENETRES', 'Fenêtres', 'test'));
        $account = $container->get(AccountRepository::class)->findOneByNumber($dossier, '607000') ?? throw new \LogicException('607000');
        // At G and B an axis under 100 % is refused; the key here holds 100 %.
        self::assertSame(['spec' => 'Le total de l’axe CENTRES fait 80 %, pas 100 % : le reste ne sera ventilé nulle part.'], $structure->saveAccountSetting($account, 'ATELIER:80', false, AssistanceLevel::Blocking, 'test')['errors']);
        self::assertSame([], $structure->saveAccountSetting($account, 'ATELIER:80 ADMINISTRATION:20', false, AssistanceLevel::Blocking, 'test')['errors']);

        return $dossier;
    }

    private function purchase(Dossier $dossier, string $analytic, string $amount = '3465.10'): Entry
    {
        return self::getContainer()->get(Ledger::class)->draft($dossier, new EntryDraft('ACH', new \DateTimeImmutable('2026-01-08'), 'FA-'.$amount, 'Achat', [
            new EntryLineDraft('607000', '', '', Money::euros($amount), null, null, $analytic),
            new EntryLineDraft('401000', 'F0001', '', null, Money::euros($amount)),
        ]), 'test');
    }

    /** @return list<array{string, string, int}> section, rate, amount of the line at `$index` */
    private static function shares(Entry $entry, int $index): array
    {
        return array_map(static fn (AnalyticAllocation $a): array => [$a->getSection()->getCode(), (string) $a->getRate(), $a->getAmount()->cents], $entry->getLines()[$index]->getAllocations());
    }
}
