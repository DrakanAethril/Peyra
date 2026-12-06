<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;
use App\Enum\Mission\SageSetAsideReason;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportEntry;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;
use App\Service\Mission\Sage\SageDecision;
use App\Service\Mission\Sage\SageDepositPlan;
use App\Service\Mission\Sage\SageFecReading;
use App\Service\Mission\Sage\SageFecRefusal;
use App\Service\Mission\Sage\SageSetAside;
use PHPUnit\Framework\TestCase;

/**
 * What a Sage deposit will do: each reason an entry is set aside and each whole refusal on entries
 * written by hand (SageFiles::plan(): 2025 closed, January 2026 closed), then the imitated exports of
 * tests/Fixtures/Sage on a copy of Menuiserie Vasseur (DemoDossierPlan) - the counts of their
 * LISEZ-MOI.md.
 */
final class SageDepositPlanTest extends TestCase
{
    public function testEachEntryTheDepositCannotHoldIsSetAsideWithItsReasonAndTheRestIsWritten(): void
    {
        $file = SageFiles::file(
            SageFiles::entry('ACH', '2026-04-01', 'OK-1', [['60750000', '', 50_000, 0, '', 'Achats divers'], ['40100000', 'SCIEHF', 0, 50_000, 'Scierie Haut Forez']]),
            SageFiles::entry('ACH', '2026-04-02', 'DESEQ', [['62260000', '', 288_000, 0], ['40100000', '401FAUR', 0, 280_000]]),
            SageFiles::entry('ACH', '2027-02-01', 'TARD', [['60760000', '', 1_000, 0, '', 'Achats futurs'], ['40100000', '401FAUR', 0, 1_000]]),
            SageFiles::entry('ACH', '2025-06-30', 'VIEUX', [['60100000', '', 1_000, 0], ['40100000', '401FAUR', 0, 1_000]]),
            SageFiles::entry('ACH', '2026-01-20', 'JANV', [['60100000', '', 1_000, 0], ['40100000', '401FAUR', 0, 1_000]]),
            SageFiles::entry('ACH', '2026-04-03', 'CL9', [['90100000', '', 1_000, 0], ['40100000', '401FAUR', 0, 1_000]]),
            SageFiles::entry('ACH', '2026-04-04', 'SANS-TIERS', [['60100000', '', 1_000, 0], ['40100000', '', 0, 1_000]]),
        );

        $plan = SageDepositPlan::of($file, SageFiles::plan(), [], []);

        self::assertInstanceOf(SageDepositPlan::class, $plan);
        self::assertSame([
            ['DESEQ', SageSetAsideReason::Unbalanced, 'L’écriture n’est pas équilibrée : écart de 80,00 au crédit.'],
            ['TARD', SageSetAsideReason::OutsideExercises, 'Le 01/02/2027 n’est dans aucun exercice du dossier.'],
            ['VIEUX', SageSetAsideReason::ClosedPeriod, 'L’exercice 2025 est clos : il ne prend plus d’écriture.'],
            ['JANV', SageSetAsideReason::ClosedPeriod, 'La période du 01/01/2026 au 31/01/2026 est close : elle ne prend plus d’écriture.'],
            ['CL9', SageSetAsideReason::NoCorrespondence, 'Le compte 90100000 n’a pas de correspondance dans le dossier : un compte du dossier commence par sa classe, de 1 à 8.'],
            ['SANS-TIERS', SageSetAsideReason::Refused, 'Le compte 401000 est collectif : indiquez le tiers.'],
        ], array_map(static fn (SageSetAside $aside): array => [$aside->entry->piece, $aside->reason, $aside->message], $plan->setAside));

        self::assertSame(['OK-1'], array_map(static fn (FecImportEntry $entry): string => $entry->document, $plan->entries));
        $written = $plan->entries[0];
        self::assertSame(['ACH', '2026-04-01', 'Écriture OK-1'], [$written->journal, $written->date->format('Y-m-d'), $written->label]);
        self::assertSame([['607500', '', 50_000, 0], ['401000', 'F0003', 0, 50_000]], array_map(static fn ($line): array => [$line->account, $line->thirdParty, $line->debit->cents, $line->credit->cents], $written->lines));

        // 607600 is a correspondence of the late entry only: not created.
        self::assertEquals([new FecImportAccount('607500', 'Achats divers', false, false)], $plan->accounts);
        self::assertEquals([new FecImportThirdParty('F0003', 'SCIEHF', 'Scierie Haut Forez', ThirdPartyKind::Supplier, '401000', 3)], $plan->thirdParties);
        self::assertSame([], $plan->journals);
        self::assertSame([], $plan->present);
        self::assertSame([], $plan->absent);
    }

    public function testAFileWithNoEntryInAnOpenExerciseIsRefusedWhole(): void
    {
        $file = SageFiles::file(
            SageFiles::entry('ACH', '2025-03-01', 'A', [['60100000', '', 1_000, 0], ['40100000', '401FAUR', 0, 1_000]]),
            SageFiles::entry('ACH', '2025-03-02', 'B', [['60100000', '', 1_000, 0], ['40100000', '401FAUR', 0, 1_000]]),
        );

        $refusal = SageDepositPlan::of($file, SageFiles::plan(), [], []);

        self::assertInstanceOf(SageFecRefusal::class, $refusal);
        self::assertSame('Les écritures de ce fichier vont du 01/03/2025 au 02/03/2025 ; le dossier attend l’exercice du 01/01/2026 au 31/12/2026. Exportez depuis Sage l’exercice de la mission.', $refusal->message);
    }

    public function testMoreThanFiveHundredEntriesToWriteRefuseTheFile(): void
    {
        $entries = [];
        for ($n = 1; $n <= 501; ++$n) {
            $entries[] = SageFiles::entry('ACH', '2026-05-04', 'F-'.$n, [['60100000', '', $n, 0], ['40100000', '401FAUR', 0, $n]]);
        }

        $refusal = SageDepositPlan::of(SageFiles::file(...$entries), SageFiles::plan(), [], []);
        self::assertInstanceOf(SageFecRefusal::class, $refusal);
        self::assertSame('Ce fichier ajouterait 501 écritures au dossier de départ, plus de 500 : le dossier Sage ne partait sans doute pas du dossier de la mission.', $refusal->message);

        $accepted = SageDepositPlan::of(SageFiles::file(...\array_slice($entries, 0, 500)), SageFiles::plan(), [], []);
        self::assertInstanceOf(SageDepositPlan::class, $accepted);
        self::assertCount(500, $accepted->entries);
    }

    public function testTheRightExportOfSage100AddsTheFivePurchasesOfApril(): void
    {
        $copy = DemoDossierPlan::copy();
        $plan = SageDepositPlan::of(SageFiles::fixture('sage100-vasseur-avril-juste.txt'), DemoDossierPlan::plan(), [], $copy);

        self::assertInstanceOf(SageDepositPlan::class, $plan);
        // The template's FEC, the opening balance as a block, every entry paired: only April is new.
        self::assertCount(239, $copy);
        self::assertSame(range(0, 238), $plan->present);
        self::assertSame(['F26-0118', 'FT-2604-31022', 'FM-2026-0158', 'FA-2604-0131', 'DEL-2026-0016'], $this->documents($plan));
        self::assertSame([], $plan->setAside);
        self::assertSame([], $plan->absent);
        self::assertSame([[], [], []], [$plan->accounts, $plan->thirdParties, $plan->journals]);

        $codes = $this->codes($plan);
        self::assertSame(['601400', SageMatch::SameRoot], $codes['account:60140000']);
        self::assertSame(['445660', SageMatch::SameRoot], $codes['account:44566000']);
        self::assertSame(['401000', SageMatch::SameRoot], $codes['account:40100000']);
        self::assertSame(['F0002', SageMatch::SameAuxiliary], $codes['third_party:401FAUR']);
        self::assertSame(['C0031', SageMatch::SameAuxiliary], $codes['third_party:411BACO']);
        self::assertSame(['AN', SageMatch::SameType], $codes['journal:RAN']);
        self::assertSame(['ACH', SageMatch::SameType], $codes['journal:AC']);

        $faure = $plan->entries[0];
        self::assertSame([['601400', '', 62_800, 0], ['445660', '', 12_560, 0], ['401000', 'F0002', 0, 75_360]], array_map(static fn ($line): array => [$line->account, $line->thirdParty, $line->debit->cents, $line->credit->cents], $faure->lines));
    }

    public function testTheExportWithTypicalErrorsSetsAsideTheUnbalancedEntryAndCreatesTheScierieOfTheStudent(): void
    {
        $plan = SageDepositPlan::of(SageFiles::fixture('sage100-vasseur-avril-erreurs.txt'), DemoDossierPlan::plan(), [], DemoDossierPlan::copy());

        self::assertInstanceOf(SageDepositPlan::class, $plan);
        self::assertSame(range(0, 238), $plan->present);
        // Forez Télécom entered twice: both written, the correction finds one in excess.
        self::assertSame(['F26-0118', 'FT-2604-31022', 'FT-2604-31022', 'FM-2026-0158', 'FA-2604-0131'], $this->documents($plan));
        self::assertSame([['DEL-2026-0016', SageSetAsideReason::Unbalanced, 'L’écriture n’est pas équilibrée : écart de 80,00 au crédit.']], array_map(static fn (SageSetAside $aside): array => [$aside->entry->piece, $aside->reason, $aside->message], $plan->setAside));

        // 607000 is in the plan of the demonstration (PCG 2026): found by its root, not created.
        self::assertSame(['607000', SageMatch::SameRoot], $this->codes($plan)['account:60700000']);
        self::assertSame('607000', $plan->entries[0]->lines[0]->account);
        self::assertSame([], $plan->accounts);
        self::assertEquals([new FecImportThirdParty('F0022', 'SCIEHF', 'Scierie Haut Forez', ThirdPartyKind::Supplier, '401000', 745)], $plan->thirdParties);
        self::assertSame('F0022', $plan->entries[4]->lines[2]->thirdParty);

        $decided = SageDepositPlan::of(SageFiles::fixture('sage100-vasseur-avril-erreurs.txt'), DemoDossierPlan::plan(), [new SageDecision(SageCodeKind::ThirdParty, 'SCIEHF', 'F0001')], DemoDossierPlan::copy());
        self::assertInstanceOf(SageDepositPlan::class, $decided);
        self::assertSame([], $decided->thirdParties);
        self::assertSame('F0001', $decided->entries[4]->lines[2]->thirdParty);
    }

    public function testTheExportOfSage50ReadsAsTheExportOfSage100(): void
    {
        $copy = DemoDossierPlan::copy();
        $plan = SageDepositPlan::of(SageFiles::fixture('sage50-vasseur-avril-juste.txt'), DemoDossierPlan::plan(), [], $copy);

        self::assertInstanceOf(SageDepositPlan::class, $plan);
        self::assertSame(range(0, 238), $plan->present);
        self::assertSame(['F26-0118', 'FT-2604-31022', 'FM-2026-0158', 'FA-2604-0131', 'DEL-2026-0016'], $this->documents($plan));
        self::assertSame(['AN', SageMatch::SameCode], $this->codes($plan)['journal:AN']);
        self::assertSame(['601400', SageMatch::SameCode], $this->codes($plan)['account:601400']);
    }

    public function testAnExportWithoutTheQuarterLeavesItAbsent(): void
    {
        // The opening balance and April only: the quarter the copy holds is « absente de l’export ».
        $entries = SageFiles::fixture('sage100-vasseur-avril-juste.txt')->entries;
        $copy = DemoDossierPlan::copy();
        $plan = SageDepositPlan::of(SageFiles::file($entries[0], ...\array_slice($entries, 239)), DemoDossierPlan::plan(), [], $copy);

        self::assertInstanceOf(SageDepositPlan::class, $plan);
        self::assertSame([0], $plan->present);
        self::assertCount(5, $plan->entries);
        self::assertCount(\count($copy) - 1, $plan->absent);
    }

    public function testTheExportOfAnotherExerciseIsRefused(): void
    {
        $refusal = SageDepositPlan::of(SageFiles::fixture('sage100-vasseur-exercice-2025.txt'), DemoDossierPlan::plan(), [], DemoDossierPlan::copy());

        self::assertInstanceOf(SageFecRefusal::class, $refusal);
        self::assertSame('Les écritures de ce fichier vont du 01/01/2025 au 08/04/2025 ; le dossier attend l’exercice du 01/01/2026 au 31/12/2026. Exportez depuis Sage l’exercice de la mission.', $refusal->message);
        // The balance does not even reach the plan: the reading refuses it.
        self::assertInstanceOf(SageFecRefusal::class, SageFecReading::read((string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/Sage/sage100-vasseur-balance-avril.csv'), 'balance.csv'));
    }

    /** @return list<string> */
    private function documents(SageDepositPlan $plan): array
    {
        return array_map(static fn (FecImportEntry $entry): string => $entry->document, $plan->entries);
    }

    /** @return array<string, array{?string, SageMatch}> by « kind:code » */
    private function codes(SageDepositPlan $plan): array
    {
        $codes = [];
        foreach ($plan->correspondences as $correspondence) {
            $codes[$correspondence->kind->value.':'.$correspondence->code] = [$correspondence->target, $correspondence->match];
        }

        return $codes;
    }
}
