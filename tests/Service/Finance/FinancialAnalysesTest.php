<?php

declare(strict_types=1);

namespace App\Tests\Service\Finance;

use App\Repository\Finance\FinancialAnalysisRepository;
use App\Service\Finance\Analysis\FinancialAnalyses;
use App\Service\Finance\Analysis\FinancialAnalysisReader;
use App\Tests\Support\BuildsLedger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The door of the financial analysis and its reading (step 5.4a): every retreatment checked before
 * anything is saved, the lease payments proposed from the books but at « Aucun filet », the answers
 * kept for the analysis's own cells only.
 */
final class FinancialAnalysesTest extends KernelTestCase
{
    use BuildsLedger;

    public function testRetreatmentsAreCheckedThenProposedOrTyped(): void
    {
        $dossier = $this->ledgerDossier();
        $date = $dossier->getDossierDate()->format('Y-m-d');
        $this->entry($dossier, 'ACH', $date, 'LOY-1', ['612200 D 412.00', '401000/F0001 C 412.00']);
        $this->entry($dossier, 'VTE', $date, 'FA-1', ['411000/C0019 D 1000.00', '706000 C 1000.00']);
        $door = self::getContainer()->get(FinancialAnalyses::class);
        $reader = self::getContainer()->get(FinancialAnalysisReader::class);

        self::assertSame([
            'leaseDepreciation' => 'Saisissez un montant positif ou nul.',
            'leaseAccumulated' => 'Les amortissements cumulés ne dépassent pas la valeur d’origine du bien.',
        ], $door->saveRetreatments($dossier, ['leaseDepreciation' => '-5', 'leaseOrigin' => '100000', 'leaseAccumulated' => '200000'], 'test'));
        self::assertNull(self::getContainer()->get(FinancialAnalysisRepository::class)->findOf($dossier), 'Nothing is saved while a field is wrong.');

        // Proposed: the lease payments read on 612, 412,00; the value added 1 000,00 - 412,00 = 588,00, retreated 1 000,00.
        $proposed = $reader->read($dossier, true);
        self::assertSame(41_200, $proposed->retreatments->leasePayments->cents);
        self::assertSame(100_000, $proposed->management?->retreated[1]->retreated->cents);
        self::assertSame(58_800, $proposed->management->valueAdded->cents);
        // At « Aucun filet » nothing is proposed: the student types it.
        self::assertSame(0, $reader->read($dossier, false)->retreatments->leasePayments->cents);

        self::assertSame([], $door->saveRetreatments($dossier, ['leasePayments' => '30000', 'leaseDepreciation' => '25000', 'leaseOrigin' => '100000', 'leaseAccumulated' => '40000', 'discountedBills' => ''], 'test'));
        $typed = $reader->read($dossier, true);
        // Typed: 300,00 of payments, 250,00 of depreciation; the lease's debt 1 000,00 - 400,00 = 600,00.
        self::assertSame([30_000, 25_000, 0, 60_000], [$typed->retreatments->leasePayments->cents, $typed->retreatments->leaseDepreciation->cents, $typed->retreatments->discountedBills->cents, $typed->retreatments->leaseDebt()->cents]);
        self::assertSame(['externalStaff' => null, 'leasePayments' => 30_000, 'leaseDepreciation' => 25_000, 'leaseOrigin' => 100_000, 'leaseAccumulated' => 40_000, 'discountedBills' => 0], $typed->saved);
        self::assertTrue($typed->functional?->isBalanced());
    }

    public function testAnswersKeepTheAnalysisCellsOnly(): void
    {
        $dossier = $this->ledgerDossier();
        $door = self::getContainer()->get(FinancialAnalyses::class);
        $cells = array_keys(self::getContainer()->get(FinancialAnalysisReader::class)->read($dossier, false)->cells());

        $door->saveAnswers($dossier, ['functional.FRNG' => 12_345, 'functional.TN' => null, 'other.cell' => 1], $cells, 'test');
        $door->saveAnswers($dossier, ['caf.additive' => -500], $cells, 'test');

        self::assertSame(['caf.additive' => -500, 'functional.FRNG' => 12_345], self::sorted(self::getContainer()->get(FinancialAnalysisRepository::class)->findOf($dossier)?->getAnswers() ?? []));
    }

    public function testTheCommentIsKeptByRubricAndTheFundingTableReadsTheOpeningBalance(): void
    {
        $dossier = $this->ledgerDossier();
        $door = self::getContainer()->get(FinancialAnalyses::class);

        self::assertSame(['cash' => 'Le texte dépasse 10'."\u{202F}".'000 caractères.'], $door->saveComments($dossier, ['activity' => 'Trop long', 'cash' => str_repeat('a', 10_001)], 'test'));
        self::assertNull(self::getContainer()->get(FinancialAnalysisRepository::class)->findOf($dossier), 'Nothing is saved while a text is too long.');
        self::assertSame([], $door->saveComments($dossier, ['activity' => "  L’activité progresse.\r\nLa VA aussi.  ", 'structure' => '   ', 'unknown' => 'ignoré'], 'test'));

        $reading = self::getContainer()->get(FinancialAnalysisReader::class)->read($dossier, true);
        self::assertSame(['activity' => "L’activité progresse.\nLa VA aussi."], $reading->comments);
        // No previous exercise: no N-1 ratios, no comparison; the funding table, when the dossier has an opening balance, compares to it.
        self::assertNull($reading->previousRatios);
        self::assertNull($reading->comparison);
        if (null !== $reading->funding) {
            self::assertSame('Bilan d’ouverture', $reading->before);
            self::assertTrue($reading->funding->agrees());
            self::assertTrue($reading->funding->flowsAgree());
        }
    }

    /**
     * @param array<string, int> $answers
     *
     * @return array<string, int>
     */
    private static function sorted(array $answers): array
    {
        ksort($answers);

        return $answers;
    }
}
