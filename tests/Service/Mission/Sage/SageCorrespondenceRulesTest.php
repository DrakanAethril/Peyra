<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Enum\Accounting\JournalType;
use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportJournal;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;
use App\Service\Mission\Sage\DossierPlan;
use App\Service\Mission\Sage\DossierPlanJournal;
use App\Service\Mission\Sage\SageCorrespondence;
use App\Service\Mission\Sage\SageCorrespondenceRules;
use App\Service\Mission\Sage\SageDecision;
use App\Service\Mission\Sage\SageFecFile;
use PHPUnit\Framework\TestCase;

/**
 * Every branch of the correspondences of a Sage export (conception § 15) on the small dossier of
 * SageFiles::plan(), each expected code worked out by hand.
 */
final class SageCorrespondenceRulesTest extends TestCase
{
    public function testAnAccountIsTheSameNumberThenTheOnlyOneOfItsRootThenCreated(): void
    {
        $file = SageFiles::file(SageFiles::entry('OD', '2026-04-10', 'X1', [
            ['401', '401FAUR', 100, 0],
            ['401000', '401FAUR', 100, 0],
            ['40100000', '401FAUR', 100, 0],
            ['4011', '', 100, 0],
            ['401100', '', 100, 0],
            ['60750000', '', 100, 0, '', 'Achats divers'],
            ['40150000', '401NEUF', 100, 0, 'Neuf', 'Fournisseurs d’immobilisations'],
            ['60110000', '', 100, 0],
            ['6A0100', '', 100, 0],
            ['901000', '', 100, 0],
            ['601234567', '', 100, 0],
            ['62260000', '', 0, 1100],
        ]));
        $decided = [new SageDecision(SageCodeKind::Account, '62260000', '622000'), new SageDecision(SageCodeKind::Account, '601234567', '699999')];
        $accounts = $this->of($file, $decided, SageCodeKind::Account);

        self::assertSame(['401000', SageMatch::SameCode], [$accounts['401']->target, $accounts['401']->match]);
        self::assertSame(['401000', SageMatch::SameCode], [$accounts['401000']->target, $accounts['401000']->match]);
        self::assertSame(['401000', SageMatch::SameRoot], [$accounts['40100000']->target, $accounts['40100000']->match]);
        self::assertSame(['401100', SageMatch::SameCode], [$accounts['4011']->target, $accounts['4011']->match]);
        self::assertSame(['401100', SageMatch::SameCode], [$accounts['401100']->target, $accounts['401100']->match]);
        // 601100 and 6011000 share the root 6011: the root padded to six digits, which the dossier holds.
        self::assertSame(['601100', SageMatch::SameRoot], [$accounts['60110000']->target, $accounts['60110000']->match]);

        self::assertSame(['607500', SageMatch::Created], [$accounts['60750000']->target, $accounts['60750000']->match]);
        self::assertEquals(new FecImportAccount('607500', 'Achats divers', false, false), $accounts['60750000']->creation);
        // Its lines name third parties: created collective, and lettrable.
        self::assertEquals(new FecImportAccount('401500', 'Fournisseurs d’immobilisations', true, true), $accounts['40150000']->creation);

        self::assertSame([null, SageMatch::None, 'un numéro de compte ne s’écrit qu’avec des chiffres.'], [$accounts['6A0100']->target, $accounts['6A0100']->match, $accounts['6A0100']->reason]);
        self::assertSame([null, 'un compte du dossier commence par sa classe, de 1 à 8.'], [$accounts['901000']->target, $accounts['901000']->reason]);
        // A decision for a code the dossier does not hold leaves the rule to answer.
        self::assertSame([null, 'un compte du dossier compte au plus 8 chiffres.'], [$accounts['601234567']->target, $accounts['601234567']->reason]);

        // The teacher's decision comes before the rule, which would have said 622600.
        self::assertSame(['622000', SageMatch::Decided], [$accounts['62260000']->target, $accounts['62260000']->match]);
    }

    public function testAThirdPartyIsItsAuxiliaryCodeThenItsCodeThenItsNameOnTheSameCollectiveThenCreated(): void
    {
        $file = SageFiles::file(SageFiles::entry('ACH', '2026-04-10', 'X2', [
            ['40100000', '401FAUR', 0, 100, 'Quinc. Faure'],
            ['40100000', 'F0001', 0, 100, 'Scierie'],
            ['40100000', 'QFAURE', 0, 100, 'QUINCAILLERIE FAURE'],
            ['40100000', '411BATX', 0, 100, 'Bâtir Loire Habitat'],
            ['40100000', 'SCIEHF', 0, 100, 'Scierie Haut Forez'],
            ['6A0100', 'ZZ1', 0, 100, 'Sans compte'],
            ['62600000', 'TEL1', 600, 0, 'Téléphone'],
        ]));
        $thirdParties = $this->of($file, [], SageCodeKind::ThirdParty);

        self::assertSame(['F0002', SageMatch::SameAuxiliary], [$thirdParties['401FAUR']->target, $thirdParties['401FAUR']->match]);
        self::assertSame(['F0001', SageMatch::SameCode], [$thirdParties['F0001']->target, $thirdParties['F0001']->match]);
        self::assertSame(['F0002', SageMatch::SameName], [$thirdParties['QFAURE']->target, $thirdParties['QFAURE']->match]);
        // The same name, but kept on 411000: not the same collective, created on 401000.
        self::assertSame(['F0003', SageMatch::Created], [$thirdParties['411BATX']->target, $thirdParties['411BATX']->match]);
        self::assertEquals(new FecImportThirdParty('F0003', '411BATX', 'Bâtir Loire Habitat', ThirdPartyKind::Supplier, '401000', 5), $thirdParties['411BATX']->creation);
        // « Scierie Haut Forez » is not « Scierie du Haut-Forez »: created, the CompAuxNum kept.
        self::assertEquals(new FecImportThirdParty('F0004', 'SCIEHF', 'Scierie Haut Forez', ThirdPartyKind::Supplier, '401000', 6), $thirdParties['SCIEHF']->creation);

        self::assertSame([null, 'son compte n’a pas de correspondance dans le dossier.'], [$thirdParties['ZZ1']->target, $thirdParties['ZZ1']->reason]);
        // On a charge account, ThirdPartyRules refuses it: no correspondence, its sentence the reason.
        self::assertSame(SageMatch::None, $thirdParties['TEL1']->match);
        self::assertSame('le compte d’un autre tiers est un compte de tiers de la classe 4 ou un emprunt (16…).', $thirdParties['TEL1']->reason);

        $decided = $this->of($file, [new SageDecision(SageCodeKind::ThirdParty, 'SCIEHF', 'F0001')], SageCodeKind::ThirdParty);
        self::assertSame(['F0001', SageMatch::Decided, null], [$decided['SCIEHF']->target, $decided['SCIEHF']->match, $decided['SCIEHF']->creation]);
    }

    public function testACreatedThirdPartyWhoseAuxiliaryCodeIsTakenOrMalformedIsProposedOne(): void
    {
        $file = SageFiles::file(SageFiles::entry('ACH', '2026-04-10', 'X3', [
            ['40100000', '123', 0, 100, 'Menuiserie Dupuis'],
            ['60100000', '', 100, 0],
        ]));
        $created = $this->of($file, [], SageCodeKind::ThirdParty)['123']->creation;

        self::assertInstanceOf(FecImportThirdParty::class, $created);
        self::assertSame(['F0003', '401MENU'], [$created->code, $created->auxiliaryCode]);
    }

    public function testAJournalIsTheSameCodeThenTheOnlyOneOfItsTypeThenTheBankOfItsCounterpartThenCreated(): void
    {
        $purchase = [['60100000', '', 1000, 0], ['44566000', '', 200, 0], ['40100000', '401FAUR', 0, 1200]];
        $file = SageFiles::file(
            SageFiles::entry('ACH', '2026-04-01', 'A1', $purchase),
            SageFiles::entry('AC', '2026-04-02', 'A2', $purchase, 'Achats'),
            SageFiles::entry('RAN', '2026-01-01', 'R1', [['51220000', '', 1000, 0], ['10130000', '', 0, 1000]], 'Reports à nouveau'),
            SageFiles::entry('BQ', '2026-04-03', 'B1', [['40100000', '401FAUR', 1200, 0], ['51220000', '', 0, 1200]], 'Banque'),
            SageFiles::entry('BQ3', '2026-04-04', 'B2', [['40100000', '401FAUR', 1200, 0], ['51230000', '', 0, 1200, '', 'Banque Postale']], 'Banque Postale'),
            SageFiles::entry('EXT', '2026-04-05', 'E1', [['60100000', '', 0, 100], ['40100000', '401FAUR', 100, 0]], 'Extournes'),
            SageFiles::entry('BANQUE POP', '2026-04-06', 'E2', [['60100000', '', 0, 100], ['40100000', '401FAUR', 100, 0]]),
        );
        $journals = $this->of($file, [], SageCodeKind::Journal);

        self::assertSame(['ACH', SageMatch::SameCode], [$journals['ACH']->target, $journals['ACH']->match]);
        self::assertSame(['ACH', SageMatch::SameType], [$journals['AC']->target, $journals['AC']->match]);
        self::assertSame(['AN', SageMatch::SameType], [$journals['RAN']->target, $journals['RAN']->match]);
        self::assertSame(['BQ2', SageMatch::SameCounterpart], [$journals['BQ']->target, $journals['BQ']->match]);
        // A bank journal on a bank the dossier does not hold: both created, the counterpart the new bank.
        self::assertEquals(new FecImportJournal('BQ3', 'Banque Postale', JournalType::Bank, '512300', 2), $journals['BQ3']->creation);
        self::assertEquals(new FecImportJournal('EXT', 'Extournes', JournalType::General, null, 2), $journals['EXT']->creation);
        self::assertSame([null, 'un code de journal compte de 1 à 6 lettres ou chiffres, sans accent.'], [$journals['BANQUEPOP']->target, $journals['BANQUEPOP']->reason]);

        $decided = $this->of($file, [new SageDecision(SageCodeKind::Journal, 'AC', 'OD')], SageCodeKind::Journal);
        self::assertSame(['OD', SageMatch::Decided], [$decided['AC']->target, $decided['AC']->match]);
    }

    public function testASecondJournalOfAKindTheDossierHoldsTwiceIsCreated(): void
    {
        $plan = SageFiles::plan();
        $twoSales = new DossierPlan($plan->accounts, $plan->thirdParties, [...$plan->journals, new DossierPlanJournal('VT2', 'Ventes export', JournalType::Sales, null)], $plan->exercises);
        $file = SageFiles::file(SageFiles::entry('VE', '2026-04-01', 'V1', [['41100000', '411BATI', 1200, 0], ['70100000', '', 0, 1200]], 'Ventes'));

        $journal = $this->index(SageCorrespondenceRules::propose($file, $twoSales, []), SageCodeKind::Journal)['VE'];
        self::assertSame(['VE', SageMatch::Created], [$journal->target, $journal->match]);
        $alone = $this->of($file, [], SageCodeKind::Journal)['VE'];
        self::assertSame(['VTE', SageMatch::SameType], [$alone->target, $alone->match]);
    }

    /**
     * @param list<SageDecision> $decisions
     *
     * @return array<array-key, SageCorrespondence> by code of Sage (a numeric one is an integer key)
     */
    private function of(SageFecFile $file, array $decisions, SageCodeKind $kind): array
    {
        return $this->index(SageCorrespondenceRules::propose($file, SageFiles::plan(), $decisions), $kind);
    }

    /**
     * @param list<SageCorrespondence> $correspondences
     *
     * @return array<array-key, SageCorrespondence>
     */
    private function index(array $correspondences, SageCodeKind $kind): array
    {
        $byCode = [];
        foreach ($correspondences as $correspondence) {
            if ($correspondence->kind === $kind) {
                $byCode[$correspondence->code] = $correspondence;
            }
        }

        return $byCode;
    }
}
